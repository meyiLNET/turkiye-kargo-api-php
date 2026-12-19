<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Drivers;

use MeyiLNET\TurkeyCargo\Contracts\CarrierDriverInterface;
use MeyiLNET\TurkeyCargo\Dto\CancelResult;
use MeyiLNET\TurkeyCargo\Dto\LabelResult;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Dto\ShipmentResult;
use MeyiLNET\TurkeyCargo\Dto\ShipmentStatus;
use MeyiLNET\TurkeyCargo\Dto\TrackingEventDto;
use MeyiLNET\TurkeyCargo\Dto\TrackingResult;
use MeyiLNET\TurkeyCargo\Support\CarrierException;
use MeyiLNET\TurkeyCargo\Support\HttpClient;
use MeyiLNET\TurkeyCargo\Support\SoapHelper;
use MeyiLNET\TurkeyCargo\Support\TurkishNormalizer;
use Throwable;

final class DhlMngDriver implements CarrierDriverInterface
{
    private const CARRIER_CODE = 'dhl_mng';
    private const PROD_BASE_URL = 'https://api.mngkargo.com.tr';
    private const SANDBOX_BASE_URL = 'https://testapi.mngkargo.com.tr';
    private const SOAP_PROD_URL = 'https://service.mngkargo.com.tr/musterikargosiparis/musterikargosiparis.asmx';
    private const SOAP_SANDBOX_URL = 'https://service.mngkargo.com.tr/tservis/musterikargosiparis.asmx';
    private const SOAP_NS = 'http://tempuri.org/';
    private const TOKEN_EXPIRY_MARGIN_SECONDS = 60;
    private const CBS_CACHE_TTL_SECONDS = 86400;

    private readonly HttpClient $http;
    private ?string $cachedJwt = null;
    private int $cachedJwtExpiresAt = 0;

    /** @var array<int, array{code: string, name: string}>|null */
    private ?array $citiesMemoryCache = null;

    /** @var array<string, array<int, array{code: string, name: string}>> */
    private array $districtsMemoryCache = [];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly array $config,
        ?HttpClient $http = null,
    ) {
        $this->http = $http ?? new HttpClient();
    }

    public function getCode(): string
    {
        return self::CARRIER_CODE;
    }

    public function getDisplayName(): string
    {
        return 'DHL Kargo (MNG)';
    }

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        return [
            'create' => true,
            'label_zpl' => !$this->isSoapMode(),
            'label_pdf' => false,
            'track' => true,
            'cancel' => true,
        ];
    }

    public function getPublicTrackingUrl(string $trackingNumber): ?string
    {
        $clean = trim($trackingNumber);
        if ($clean === '') {
            return null;
        }

        return 'https://www.mngkargo.com.tr/gonderi-takip?kod=' . rawurlencode($clean);
    }

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array
    {
        $errors = [];

        if (trim((string) ($this->config['customer_number'] ?? '')) === '') {
            $errors[] = 'DHL Kargo (MNG) için Müşteri Numarası alanı zorunludur.';
        }
        if (trim((string) ($this->config['password'] ?? '')) === '') {
            $errors[] = 'DHL Kargo (MNG) için Şifre alanı zorunludur.';
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{ok: bool, message: string, http_status?: ?int, details?: array<string, mixed>}
     */
    public function testConnection(): array
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            return [
                'ok' => false,
                'message' => implode(' ', $validation['errors']),
                'http_status' => null,
                'details' => ['errors' => $validation['errors']],
            ];
        }

        if ($this->isSoapMode()) {
            return $this->testSoapConnection();
        }

        try {
            $this->getToken(true);

            return [
                'ok' => true,
                'message' => 'DHL Kargo (MNG) bağlantısı başarılı (JWT alındı).',
                'http_status' => 200,
            ];
        } catch (CarrierException $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'http_status' => $e->getHttpStatus(),
                'details' => [
                    'carrier' => self::CARRIER_CODE,
                ],
            ];
        }
    }

    public function getToken(bool $forceRefresh = false): string
    {
        $this->assertValidConfig();

        $now = time();
        if (
            !$forceRefresh
            && $this->cachedJwt !== null
            && $this->cachedJwt !== ''
            && ($this->cachedJwtExpiresAt - self::TOKEN_EXPIRY_MARGIN_SECONDS) > $now
        ) {
            return $this->cachedJwt;
        }

        $cachePath = $this->getTokenCachePath();
        if (!$forceRefresh) {
            $cached = $this->readJsonCache($cachePath);
            if (is_array($cached)) {
                $jwt = trim((string) ($cached['jwt'] ?? ''));
                $expiresAt = (int) ($cached['expires_at'] ?? 0);
                if ($jwt !== '' && ($expiresAt - self::TOKEN_EXPIRY_MARGIN_SECONDS) > $now) {
                    $this->cachedJwt = $jwt;
                    $this->cachedJwtExpiresAt = $expiresAt;

                    return $jwt;
                }
            }
        }

        $url = $this->getBaseUrl() . '/mngapi/api/token';
        $payload = [
            'customerNumber' => trim((string) $this->config['customer_number']),
            'password' => (string) $this->config['password'],
            'identityType' => (int) ($this->config['identity_type'] ?? 1),
        ];

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
        $clientId = trim((string) ($this->config['client_id'] ?? ''));
        if ($clientId !== '') {
            $headers['X-IBM-Client-Id'] = $clientId;
        }
        $clientSecret = trim((string) ($this->config['client_secret'] ?? ''));
        if ($clientSecret !== '') {
            $headers['X-IBM-Client-Secret'] = $clientSecret;
        }

        $response = $this->http->requestJson('POST', $url, $headers, $payload);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $errorMessage = $this->extractErrorMessage($response['json'], $response['body']);
            $note = $this->missingIbmCredentialsNote($response['status']);
            throw new CarrierException(
                "DHL Kargo (MNG) kimlik doğrulama hatası (HTTP {$response['status']}): {$errorMessage}{$note}",
                self::CARRIER_CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                HttpClient::redactPayload($this->encodeJson($payload)),
            );
        }

        $json = is_array($response['json']) ? $response['json'] : [];
        $jwt = trim((string) ($json['jwt'] ?? ''));
        if ($jwt === '') {
            throw new CarrierException(
                'DHL Kargo (MNG) token yanıtında JWT bulunamadı.',
                self::CARRIER_CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                HttpClient::redactPayload($this->encodeJson($payload)),
            );
        }

        $expiresAt = $this->parseTokenExpiry((string) ($json['jwtExpireDate'] ?? ''));
        $this->cachedJwt = $jwt;
        $this->cachedJwtExpiresAt = $expiresAt;

        $this->writeJsonCache($cachePath, [
            'jwt' => $jwt,
            'expires_at' => $expiresAt,
        ]);

        return $jwt;
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->assertValidConfig();

        if ($this->isSoapMode()) {
            return $this->createShipmentSoap($request);
        }

        $pieceCount = max(1, $request->parcel->pieceCount);
        $perPieceKg = (int) max(1, ceil($request->parcel->weightKg / $pieceCount));
        $perPieceDesi = (int) max(1, ceil($request->parcel->desi / $pieceCount));
        $content = trim($request->parcel->content) !== ''
            ? trim($request->parcel->content)
            : 'Sipariş ' . $request->orderNumber;

        $orderPieceList = [];
        for ($i = 1; $i <= $pieceCount; $i++) {
            $orderPieceList[] = [
                'barcode' => "{$request->referenceId}_PARCA{$i}",
                'desi' => $perPieceDesi,
                'kg' => $perPieceKg,
                'content' => $content,
            ];
        }

        $isCod = $request->codAmount > 0.0 ? 1 : 0;
        $codAmount = $isCod === 1 ? round($request->codAmount, 2) : 0.0;
        $paymentType = strtolower(trim($request->paymentType)) === 'receiver' ? 2 : 1;
        $billOfLandingId = trim($request->orderNumber) !== '' ? trim($request->orderNumber) : $request->referenceId;

        $rawResponses = [];

        if (empty($this->config['barcode_only_mode'])) {
            $location = $this->resolveCityAndDistrict($request->receiver->city, $request->receiver->district);
            $addressText = trim(implode(' ', array_filter([
                trim($request->receiver->neighborhood),
                trim($request->receiver->addressLine),
            ], static fn (string $part): bool => $part !== '')));

            $orderPayload = [
                'order' => [
                    'referenceId' => $request->referenceId,
                    'barcode' => $request->referenceId,
                    'billOfLandingId' => $billOfLandingId,
                    'isCOD' => $isCod,
                    'codAmount' => $codAmount,
                    'shipmentServiceType' => 1,
                    'packagingType' => 3,
                    'content' => $content,
                    'smsPreference1' => 0,
                    'smsPreference2' => 0,
                    'smsPreference3' => 0,
                    'paymentType' => $paymentType,
                    'deliveryType' => 1,
                    'description' => $request->note,
                ],
                'orderPieceList' => $orderPieceList,
                'recipient' => [
                    'cityCode' => $location['cityCode'],
                    'cityName' => $location['cityName'],
                    'districtCode' => $location['districtCode'],
                    'districtName' => $location['districtName'],
                    'address' => $addressText,
                    'email' => trim($request->receiver->email),
                    'fullName' => trim($request->receiver->fullName),
                    'mobilePhoneNumber' => TurkishNormalizer::normalizePhone($request->receiver->phone),
                    'taxNumber' => trim($request->receiver->taxNumber) !== ''
                        ? trim($request->receiver->taxNumber)
                        : trim($request->receiver->tcIdentity),
                ],
            ];

            $orderResponse = $this->authenticatedRequest('POST', '/mngapi/api/standardcmdapi/createOrder', $orderPayload);
            $rawResponses['createOrder'] = $orderResponse['json'] ?? $orderResponse['body'];
        }

        $barcodePayload = [
            'referenceId' => $request->referenceId,
            'billOfLandingId' => $billOfLandingId,
            'isCOD' => $isCod,
            'codAmount' => $codAmount,
            'packagingType' => 3,
            'printReferenceBarcodeOnError' => true,
            'message' => $request->note,
            'orderPieceList' => $orderPieceList,
        ];

        $barcodeResponse = $this->authenticatedRequest('POST', '/mngapi/api/barcodecmdapi/createbarcode', $barcodePayload);
        $barcodeData = is_array($barcodeResponse['json']) ? $barcodeResponse['json'] : [];
        $rawResponses['createBarcode'] = $barcodeResponse['json'] ?? $barcodeResponse['body'];

        $shipmentId = trim((string) ($barcodeData['shipmentId'] ?? $barcodeData['invoiceId'] ?? ''));
        $responseRefId = trim((string) ($barcodeData['referenceId'] ?? $request->referenceId));
        if ($shipmentId === '') {
            $shipmentId = $responseRefId !== '' ? $responseRefId : $request->referenceId;
        }

        $trackingNo = $shipmentId;
        $extracted = $this->extractBarcodesAndZpl($barcodeData);
        $barcodeValue = $extracted['barcodeValue'] !== '' ? $extracted['barcodeValue'] : $trackingNo;

        $label = null;
        if ($extracted['zplChunks'] !== []) {
            $label = new LabelResult(
                'zpl',
                implode("\n", $extracted['zplChunks']),
                $trackingNo,
                'zpl',
            );
        }

        return new ShipmentResult(
            carrierShipmentId: $shipmentId,
            referenceId: $responseRefId,
            trackingNumber: $trackingNo,
            barcodeValue: $barcodeValue,
            trackingUrl: $this->getPublicTrackingUrl($trackingNo),
            label: $label,
            rawResponse: $rawResponses,
        );
    }

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult
    {
        $this->assertValidConfig();

        if ($this->isSoapMode()) {
            return null;
        }

        $payload = [
            'referenceId' => trim($referenceId),
            'shipmentId' => trim((string) ($carrierShipmentId ?? '')),
        ];

        $response = $this->authenticatedRequest('POST', '/mngapi/api/barcodecmdapi/getbarcode', $payload);
        $data = is_array($response['json']) ? $response['json'] : [];

        $extracted = $this->extractBarcodesAndZpl($data);
        if ($extracted['zplChunks'] === [] && str_contains($response['body'], '^XA')) {
            $extracted['zplChunks'][] = trim($response['body']);
        }

        if ($extracted['zplChunks'] === []) {
            return null;
        }

        $barcodeValue = $extracted['barcodeValue'] !== ''
            ? $extracted['barcodeValue']
            : ($payload['shipmentId'] !== '' ? $payload['shipmentId'] : $payload['referenceId']);

        return new LabelResult(
            'zpl',
            implode("\n", $extracted['zplChunks']),
            $barcodeValue,
            'zpl',
        );
    }

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $this->assertValidConfig();

        if ($this->isSoapMode()) {
            return $this->trackShipmentSoap($trackingNumber, $referenceId);
        }

        $cleanTracking = trim($trackingNumber);
        if ($cleanTracking === '') {
            throw new CarrierException(
                'Takip numarası boş olamaz.',
                self::CARRIER_CODE,
            );
        }

        $path = '/mngapi/api/standardqueryapi/trackshipmentByShipmentId/' . rawurlencode($cleanTracking);
        $response = $this->authenticatedRequest('GET', $path);
        $json = $response['json'];

        $rawEvents = [];
        if (is_array($json)) {
            if (array_is_list($json)) {
                $rawEvents = $json;
            } elseif (isset($json['events']) && is_array($json['events'])) {
                $rawEvents = $json['events'];
            } elseif (isset($json['data']) && is_array($json['data'])) {
                $rawEvents = $json['data'];
            }
        }

        $events = [];
        $lastRawStatus = '';
        $lastDescription = '';

        foreach ($rawEvents as $item) {
            if (!is_array($item)) {
                continue;
            }

            $rawStatus = trim((string) ($item['eventStatus'] ?? $item['shipmentStatusCode'] ?? $item['status'] ?? ''));
            $description = trim((string) ($item['description'] ?? ''));
            if ($description === '') {
                $description = $rawStatus !== '' ? $rawStatus : 'Durum güncellendi';
            }

            $rawDate = trim((string) ($item['eventDateTime'] ?? $item['eventDate'] ?? $item['date'] ?? ''));
            $parsedDate = TurkishNormalizer::parseDate($rawDate);
            $location = trim((string) ($item['location'] ?? $item['unitName'] ?? ''));

            $events[] = new TrackingEventDto(
                timestamp: $parsedDate !== '' ? $parsedDate : $rawDate,
                description: $description,
                location: $location,
                rawStatus: $rawStatus,
            );

            $lastRawStatus = $rawStatus;
            $lastDescription = $description;
        }

        $status = $lastRawStatus !== '' ? $this->mapMngStatus($lastRawStatus) : ShipmentStatus::Unknown;
        $statusDescription = $lastDescription !== '' ? $lastDescription : $status->labelTr();

        return new TrackingResult(
            trackingNumber: $cleanTracking,
            status: $status,
            statusDescription: $statusDescription,
            events: $events,
            trackingUrl: $this->getPublicTrackingUrl($cleanTracking),
            rawResponse: $json ?? $response['body'],
        );
    }

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $this->assertValidConfig();

        if ($this->isSoapMode()) {
            return $this->cancelShipmentSoap($trackingNumber, $referenceId);
        }

        $cleanTracking = trim($trackingNumber);
        $ref = ($referenceId !== null && trim($referenceId) !== '') ? trim($referenceId) : $cleanTracking;

        if ($ref === '' && $cleanTracking === '') {
            throw new CarrierException(
                'İptal işlemi için takip numarası veya referans numarası gereklidir.',
                self::CARRIER_CODE,
            );
        }

        try {
            $response = $this->authenticatedRequest('PUT', '/mngapi/api/barcodecmdapi/cancelshipment', [
                'referenceId' => $ref,
                'shipmentId' => $cleanTracking !== '' ? $cleanTracking : $ref,
            ]);

            return new CancelResult(
                trackingNumber: $cleanTracking !== '' ? $cleanTracking : $ref,
                cancelled: true,
                message: 'DHL Kargo (MNG) gönderisi iptal edildi.',
                rawResponse: $response['json'] ?? $response['body'],
            );
        } catch (CarrierException $e) {
            if ($e->getHttpStatus() !== 404) {
                throw $e;
            }

            $fallbackResponse = $this->authenticatedRequest(
                'PUT',
                '/mngapi/api/standardcmdapi/cancelorder/' . rawurlencode($ref),
            );

            return new CancelResult(
                trackingNumber: $cleanTracking !== '' ? $cleanTracking : $ref,
                cancelled: true,
                message: 'DHL Kargo (MNG) siparişi iptal edildi.',
                rawResponse: $fallbackResponse['json'] ?? $fallbackResponse['body'],
            );
        }
    }

    /**
     * Execute an authenticated MNG API request, retrying once with a refreshed JWT on HTTP 401.
     *
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    private function authenticatedRequest(string $method, string $path, ?array $payload = null, int $timeout = 25): array
    {
        $url = $this->getBaseUrl() . $path;
        $jwt = $this->getToken(false);

        $response = $this->http->requestJson($method, $url, $this->buildAuthHeaders($jwt), $payload, $timeout);

        if ($response['status'] === 401) {
            $jwt = $this->getToken(true);
            $response = $this->http->requestJson($method, $url, $this->buildAuthHeaders($jwt), $payload, $timeout);
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $errorMessage = $this->extractErrorMessage($response['json'], $response['body']);
            $note = $this->missingIbmCredentialsNote($response['status']);
            throw new CarrierException(
                "DHL Kargo (MNG) API hatası (HTTP {$response['status']}): {$errorMessage}{$note}",
                self::CARRIER_CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                $payload !== null ? HttpClient::redactPayload($this->encodeJson($payload)) : null,
            );
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function buildAuthHeaders(string $jwt): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $jwt,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        $clientId = trim((string) ($this->config['client_id'] ?? ''));
        if ($clientId !== '') {
            $headers['X-IBM-Client-Id'] = $clientId;
        }

        $clientSecret = trim((string) ($this->config['client_secret'] ?? ''));
        if ($clientSecret !== '') {
            $headers['X-IBM-Client-Secret'] = $clientSecret;
        }

        return $headers;
    }

    private function missingIbmCredentialsNote(int $httpStatus): string
    {
        if (!in_array($httpStatus, [401, 403], true)) {
            return '';
        }

        $clientId = trim((string) ($this->config['client_id'] ?? ''));
        $clientSecret = trim((string) ($this->config['client_secret'] ?? ''));
        if ($clientId === '' || $clientSecret === '') {
            return ' (Not: Doğrudan MNG/DHL ApiZone kullanımı için IBM Client ID ve IBM Client Secret alanlarının apizone.mngkargo.com.tr üzerinden alınıp girilmesi gerekir.)';
        }

        return '';
    }

    /**
     * Resolve MNG city and district codes via CBS Info API with graceful fallback.
     *
     * @return array{cityCode: string, cityName: string, districtCode: string, districtName: string}
     */
    private function resolveCityAndDistrict(string $cityName, string $districtName): array
    {
        $cleanCity = trim($cityName);
        $cleanDistrict = trim($districtName);

        $result = [
            'cityCode' => '',
            'cityName' => $cleanCity,
            'districtCode' => '',
            'districtName' => $cleanDistrict,
        ];

        if ($cleanCity === '') {
            return $result;
        }

        try {
            $cities = $this->fetchCities();
            $matchedCity = $this->fuzzyMatchLocation($cities, $cleanCity);
            if ($matchedCity === null) {
                return $result;
            }

            $result['cityCode'] = $matchedCity['code'];
            $result['cityName'] = $matchedCity['name'] !== '' ? $matchedCity['name'] : $cleanCity;

            if ($cleanDistrict !== '' && $matchedCity['code'] !== '') {
                $districts = $this->fetchDistricts($matchedCity['code']);
                $matchedDistrict = $this->fuzzyMatchLocation($districts, $cleanDistrict);
                if ($matchedDistrict !== null) {
                    $result['districtCode'] = $matchedDistrict['code'];
                    $result['districtName'] = $matchedDistrict['name'] !== '' ? $matchedDistrict['name'] : $cleanDistrict;
                }
            }
        } catch (Throwable) {
            // Gracefully fall back to plain cityName/districtName so order creation never crashes unnecessarily.
        }

        return $result;
    }

    /**
     * @return array<int, array{code: string, name: string}>
     */
    private function fetchCities(): array
    {
        if ($this->citiesMemoryCache !== null) {
            return $this->citiesMemoryCache;
        }

        $cacheKey = substr(hash('sha256', $this->getBaseUrl()), 0, 12);
        $cachePath = $this->storageCachePath("shipping_mng_cities_{$cacheKey}.json");
        $cached = $this->readJsonCache($cachePath);

        if (
            is_array($cached)
            && isset($cached['fetched_at'], $cached['items'])
            && is_array($cached['items'])
            && ((int) $cached['fetched_at'] + self::CBS_CACHE_TTL_SECONDS) > time()
        ) {
            $this->citiesMemoryCache = $this->normalizeLocationList($cached['items']);

            return $this->citiesMemoryCache;
        }

        $response = $this->authenticatedRequest('GET', '/mngapi/api/cbsinfoapi/getcities');
        $items = is_array($response['json']) ? $this->normalizeLocationList($response['json']) : [];

        if ($items !== []) {
            $this->citiesMemoryCache = $items;
            $this->writeJsonCache($cachePath, [
                'fetched_at' => time(),
                'items' => $items,
            ]);
        }

        return $items;
    }

    /**
     * @return array<int, array{code: string, name: string}>
     */
    private function fetchDistricts(string $cityCode): array
    {
        if (isset($this->districtsMemoryCache[$cityCode])) {
            return $this->districtsMemoryCache[$cityCode];
        }

        $safeCityCode = (string) preg_replace('/[^a-zA-Z0-9_-]/', '', $cityCode);
        $cacheKey = substr(hash('sha256', $this->getBaseUrl()), 0, 12);
        $cachePath = $this->storageCachePath("shipping_mng_districts_{$cacheKey}_{$safeCityCode}.json");
        $cached = $this->readJsonCache($cachePath);

        if (
            is_array($cached)
            && isset($cached['fetched_at'], $cached['items'])
            && is_array($cached['items'])
            && ((int) $cached['fetched_at'] + self::CBS_CACHE_TTL_SECONDS) > time()
        ) {
            $this->districtsMemoryCache[$cityCode] = $this->normalizeLocationList($cached['items']);

            return $this->districtsMemoryCache[$cityCode];
        }

        $response = $this->authenticatedRequest(
            'GET',
            '/mngapi/api/cbsinfoapi/getdistricts/' . rawurlencode($cityCode),
        );
        $items = is_array($response['json']) ? $this->normalizeLocationList($response['json']) : [];

        if ($items !== []) {
            $this->districtsMemoryCache[$cityCode] = $items;
            $this->writeJsonCache($cachePath, [
                'fetched_at' => time(),
                'items' => $items,
            ]);
        }

        return $items;
    }

    /**
     * @param array<mixed> $rawList
     * @return array<int, array{code: string, name: string}>
     */
    private function normalizeLocationList(array $rawList): array
    {
        $items = [];
        foreach ($rawList as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $code = trim((string) ($entry['code'] ?? $entry['cityCode'] ?? $entry['districtCode'] ?? ''));
            $name = trim((string) ($entry['name'] ?? $entry['cityName'] ?? $entry['districtName'] ?? ''));
            if ($code !== '' && $name !== '') {
                $items[] = ['code' => $code, 'name' => $name];
            }
        }

        return $items;
    }

    /**
     * @param array<int, array{code: string, name: string}> $items
     * @return array{code: string, name: string}|null
     */
    private function fuzzyMatchLocation(array $items, string $needle): ?array
    {
        $target = TurkishNormalizer::fold($needle);
        $compactTarget = $this->compactFold($needle);
        if ($compactTarget === '') {
            return null;
        }

        // Exact folded match first
        foreach ($items as $item) {
            if (TurkishNormalizer::fold($item['name']) === $target || $this->compactFold($item['name']) === $compactTarget) {
                return $item;
            }
        }

        // Prefix / contains fallback
        foreach ($items as $item) {
            $candidate = $this->compactFold($item['name']);
            if ($candidate !== '' && (str_contains($candidate, $compactTarget) || str_contains($compactTarget, $candidate))) {
                return $item;
            }
        }

        return null;
    }

    private function mapMngStatus(string $rawStatus): ShipmentStatus
    {
        $key = $this->compactFold($rawStatus);

        return match ($key) {
            '1', 'gonderihazirlandi' => ShipmentStatus::Created,
            '2', 'transferasamasinda', '3', 'teslimatbirimineulasti' => ShipmentStatus::InTransit,
            '4', 'aliciadresineyonlendirildi' => ShipmentStatus::OutForDelivery,
            '5', 'teslimedildi' => ShipmentStatus::Delivered,
            '6', 'teslimedilemedi', '8', 'destekgerekiyor' => ShipmentStatus::Exception,
            '7', 'gerigeliyor' => ShipmentStatus::Returned,
            default => ShipmentStatus::fromString($rawStatus),
        };
    }

    /**
     * Extract non-ZPL barcode value and any ZPL label chunks (^XA) from MNG barcode responses.
     *
     * @param array<mixed> $data
     * @return array{barcodeValue: string, zplChunks: list<string>}
     */
    private function extractBarcodesAndZpl(array $data): array
    {
        $zplChunks = [];
        $barcodeValue = '';

        $barcodes = $data['barcodes'] ?? null;
        if (is_array($barcodes)) {
            foreach ($barcodes as $entry) {
                $val = is_array($entry)
                    ? trim((string) ($entry['value'] ?? $entry['barcode'] ?? ''))
                    : trim((string) $entry);

                if ($val === '') {
                    continue;
                }

                if (str_contains($val, '^XA')) {
                    $zplChunks[] = $val;
                } elseif ($barcodeValue === '') {
                    $barcodeValue = $val;
                }
            }
        }

        foreach (['zpl', 'barcode', 'value'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $val = trim($data[$key]);
                if ($val !== '' && str_contains($val, '^XA') && !in_array($val, $zplChunks, true)) {
                    $zplChunks[] = $val;
                } elseif ($val !== '' && $barcodeValue === '' && !str_contains($val, '^XA')) {
                    $barcodeValue = $val;
                }
            }
        }

        return [
            'barcodeValue' => $barcodeValue,
            'zplChunks' => $zplChunks,
        ];
    }

    private function getBaseUrl(): string
    {
        $custom = trim((string) ($this->config['custom_base_url'] ?? ''));
        if ($custom !== '') {
            return rtrim($custom, '/');
        }

        $environment = strtolower(trim((string) ($this->config['environment'] ?? 'sandbox')));

        return $environment === 'production' ? self::PROD_BASE_URL : self::SANDBOX_BASE_URL;
    }

    private function getTokenCachePath(): string
    {
        $baseUrl = $this->getBaseUrl();
        $clientId = trim((string) ($this->config['client_id'] ?? ''));
        $customerNumber = trim((string) ($this->config['customer_number'] ?? ''));
        $hash = substr(hash('sha256', "{$baseUrl}|{$clientId}|{$customerNumber}"), 0, 16);

        return $this->storageCachePath("shipping_mng_token_{$hash}.json");
    }

    private function storageCachePath(string $filename): string
    {
        $configured = trim((string) ($this->config['cache_dir'] ?? ''));
        $baseDir = $configured !== ''
            ? rtrim($configured, "/\\")
            : rtrim(sys_get_temp_dir(), "/\\") . DIRECTORY_SEPARATOR . 'turkey-cargo-php-cache';

        return $baseDir . DIRECTORY_SEPARATOR . $filename;
    }

    private function parseTokenExpiry(string $jwtExpireDate): int
    {
        $parsed = TurkishNormalizer::parseDate($jwtExpireDate);
        if ($parsed !== '') {
            $timestamp = strtotime($parsed);
            if ($timestamp !== false && $timestamp > 0) {
                return $timestamp;
            }
        }

        return time() + 3600;
    }

    private function compactFold(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', TurkishNormalizer::fold($value));
    }

    private function assertValidConfig(): void
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            throw new CarrierException(
                implode(' ', $validation['errors']),
                self::CARRIER_CODE,
            );
        }
    }

    /**
     * @param mixed $json
     */
    private function extractErrorMessage(mixed $json, string $rawBody): string
    {
        if (is_array($json)) {
            $candidates = [
                $json['error']['description'] ?? null,
                $json['error']['message'] ?? null,
                $json['errorDescription'] ?? null,
                $json['moreInformation'] ?? null,
                $json['message'] ?? null,
                $json['detail'] ?? null,
                $json['title'] ?? null,
            ];
            foreach ($candidates as $candidate) {
                if (is_string($candidate) && trim($candidate) !== '') {
                    return trim($candidate);
                }
            }
        }

        $trimmed = trim($rawBody);
        if ($trimmed !== '') {
            return mb_substr($trimmed, 0, 300, 'UTF-8');
        }

        return 'Bilinmeyen API hatası.';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodeJson(array $payload): string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJsonCache(string $path): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJsonCache(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return;
        }

        file_put_contents($path, $encoded, LOCK_EX);
    }

    private function isSoapMode(): bool
    {
        return strtolower(trim((string) ($this->config['api_mode'] ?? 'soap'))) === 'soap';
    }

    private function getSoapEndpoint(): string
    {
        $custom = trim((string) ($this->config['custom_base_url'] ?? ''));
        if ($custom !== '') {
            $clean = rtrim($custom, '/');
            if (!str_ends_with(strtolower($clean), '.asmx')) {
                $clean .= '/musterikargosiparis.asmx';
            }

            return $clean;
        }

        $env = strtolower(trim((string) ($this->config['environment'] ?? 'sandbox')));

        return $env === 'production' ? self::SOAP_PROD_URL : self::SOAP_SANDBOX_URL;
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: \SimpleXMLElement, status: int}
     */
    private function soapCall(string $operation, string $bodyXml): array
    {
        return SoapHelper::call(
            $this->http,
            $this->getSoapEndpoint(),
            self::SOAP_NS . $operation,
            $bodyXml,
            self::CARRIER_CODE,
        );
    }

    /**
     * @return array{ok: bool, message: string, http_status?: ?int, details?: array<string, mixed>}
     */
    private function testSoapConnection(): array
    {
        $user = SoapHelper::escapeXml(trim((string) ($this->config['customer_number'] ?? '')));
        $pass = SoapHelper::escapeXml((string) ($this->config['password'] ?? ''));

        $bodyXml = '<KargoTakipByReferans xmlns="' . self::SOAP_NS . '">'
            . "<pKullanici>{$user}</pKullanici>"
            . "<pSifre>{$pass}</pSifre>"
            . '<pReferansId>CONN-TEST-0</pReferansId>'
            . '</KargoTakipByReferans>';

        try {
            $res = $this->soapCall('KargoTakipByReferans', $bodyXml);
            $xml = $res['simpleXml'];
            $errText = trim((string) (SoapHelper::findFirstText($xml, 'pWsError') ?? SoapHelper::findFirstText($xml, 'faultstring') ?? ''));
            $fullFolded = TurkishNormalizer::fold($errText !== '' ? $errText : strip_tags($res['xml']));

            if (
                str_contains($fullFolded, 'sifre')
                || str_contains($fullFolded, 'kullanici')
                || str_contains($fullFolded, 'yetki')
                || str_contains($fullFolded, 'unauthorized')
                || (str_contains($fullFolded, 'hatali') && (str_contains($fullFolded, 'giris') || str_contains($fullFolded, 'musteri')))
            ) {
                return [
                    'ok' => false,
                    'message' => 'DHL Kargo (MNG SOAP) kimlik doğrulama hatası: ' . ($errText !== '' ? $errText : 'Müşteri numarası veya şifre hatalı.'),
                    'http_status' => $res['status'],
                ];
            }

            return [
                'ok' => true,
                'message' => 'DHL Kargo (MNG SOAP) bağlantısı başarılı.',
                'http_status' => $res['status'],
            ];
        } catch (CarrierException $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'http_status' => $e->getHttpStatus(),
                'details' => ['carrier' => self::CARRIER_CODE, 'protocol' => 'soap'],
            ];
        }
    }

    private function createShipmentSoap(ShipmentRequest $request): ShipmentResult
    {
        $pieceCount = max(1, $request->parcel->pieceCount);
        $perPieceKg = (int) max(1, ceil($request->parcel->weightKg / $pieceCount));
        $perPieceDesi = (int) max(1, ceil($request->parcel->desi / $pieceCount));
        $kgDesi = max($perPieceKg, $perPieceDesi);
        $content = trim($request->parcel->content) !== ''
            ? trim($request->parcel->content)
            : 'Siparis ' . $request->orderNumber;
        $safeParcaContent = str_replace([':', ';', "\r", "\n"], ' ', $content);

        $parcaChunks = [];
        for ($i = 1; $i <= $pieceCount; $i++) {
            $parcaChunks[] = "{$perPieceDesi}:{$perPieceKg}:{$kgDesi}:{$safeParcaContent}:1:;";
        }
        $parcaList = implode('', $parcaChunks);

        $isCod = ($request->paymentType === 'cod' && $request->codAmount > 0.0) ? 1 : 0;
        $kiymet = $isCod === 1 ? number_format(round($request->codAmount, 2), 2, ',', '') : '0';
        $odemeSekli = strtolower(trim($request->paymentType)) === 'receiver' ? 'U' : 'P';
        $malBedeliOdemeSekli = $isCod === 1 ? 'NAKIT' : '';

        $addressText = trim(implode(' ', array_filter([
            trim($request->receiver->neighborhood),
            trim($request->receiver->addressLine),
        ], static fn (string $part): bool => $part !== '')));
        if ($addressText === '') {
            $addressText = trim($request->receiver->district . ' ' . $request->receiver->city);
        }

        $taxOrTc = trim($request->receiver->taxNumber) !== ''
            ? trim($request->receiver->taxNumber)
            : trim($request->receiver->tcIdentity);

        $e = static fn (string $v): string => SoapHelper::escapeXml($v);
        $user = trim((string) ($this->config['customer_number'] ?? ''));
        $pass = (string) ($this->config['password'] ?? '');

        $bodyXml = '<SiparisGirisiDetayliV3 xmlns="' . self::SOAP_NS . '">'
            . '<pChIrsaliyeNo>' . $e($request->orderNumber) . '</pChIrsaliyeNo>'
            . '<pPrKiymet>' . $e($kiymet) . '</pPrKiymet>'
            . '<pChBarkod>' . $e($request->referenceId) . '</pChBarkod>'
            . '<pChIcerik>' . $e($content) . '</pChIcerik>'
            . '<pGonderiHizmetSekli>NORMAL</pGonderiHizmetSekli>'
            . '<pTeslimSekli>1</pTeslimSekli>'
            . '<pFlAlSms>0</pFlAlSms>'
            . '<pFlGnSms>0</pFlGnSms>'
            . '<pKargoParcaList>' . $e($parcaList) . '</pKargoParcaList>'
            . '<pAliciMusteriMngNo></pAliciMusteriMngNo>'
            . '<pAliciMusteriBayiNo></pAliciMusteriBayiNo>'
            . '<pAliciMusteriAdi>' . $e(trim($request->receiver->fullName)) . '</pAliciMusteriAdi>'
            . '<pChSiparisNo>' . $e($request->referenceId) . '</pChSiparisNo>'
            . '<pLuOdemeSekli>' . $e($odemeSekli) . '</pLuOdemeSekli>'
            . '<pFlAdresFarkli>0</pFlAdresFarkli>'
            . '<pChIl>' . $e(TurkishNormalizer::upperTr($request->receiver->city)) . '</pChIl>'
            . '<pChIlce>' . $e(TurkishNormalizer::upperTr($request->receiver->district)) . '</pChIlce>'
            . '<pChAdres>' . $e($addressText) . '</pChAdres>'
            . '<pChSemt></pChSemt>'
            . '<pChMahalle>' . $e(trim($request->receiver->neighborhood)) . '</pChMahalle>'
            . '<pChMeydanBulvar></pChMeydanBulvar>'
            . '<pChCadde></pChCadde>'
            . '<pChSokak></pChSokak>'
            . '<pChTelEv></pChTelEv>'
            . '<pChTelCep>' . $e(TurkishNormalizer::normalizePhone($request->receiver->phone)) . '</pChTelCep>'
            . '<pChTelIs></pChTelIs>'
            . '<pChFax></pChFax>'
            . '<pChEmail>' . $e(trim($request->receiver->email)) . '</pChEmail>'
            . '<pChVergiDairesi></pChVergiDairesi>'
            . '<pChVergiNumarasi>' . $e($taxOrTc) . '</pChVergiNumarasi>'
            . '<pFlKapidaOdeme>' . $isCod . '</pFlKapidaOdeme>'
            . '<pMalBedeliOdemeSekli>' . $e($malBedeliOdemeSekli) . '</pMalBedeliOdemeSekli>'
            . '<pPlatformKisaAdi></pPlatformKisaAdi>'
            . '<pPlatformSatisKodu></pPlatformSatisKodu>'
            . '<pKullaniciAdi>' . $e($user) . '</pKullaniciAdi>'
            . '<pSifre>' . $e($pass) . '</pSifre>'
            . '</SiparisGirisiDetayliV3>';

        $res = $this->soapCall('SiparisGirisiDetayliV3', $bodyXml);
        $resultText = trim((string) (SoapHelper::findFirstText($res['simpleXml'], 'SiparisGirisiDetayliV3Result') ?? ''));

        if ($resultText !== '1') {
            $errMsg = $resultText !== '' ? $resultText : 'MNG SOAP servisinden geçersiz yanıt döndü.';
            throw new CarrierException(
                "DHL Kargo (MNG SOAP) gönderi hatası: {$errMsg}",
                self::CARRIER_CODE,
                $res['status'],
                HttpClient::redactPayload($res['xml']),
                HttpClient::redactPayload($bodyXml),
            );
        }

        return new ShipmentResult(
            carrierShipmentId: $request->referenceId,
            referenceId: $request->referenceId,
            trackingNumber: '',
            barcodeValue: $request->referenceId,
            trackingUrl: null,
            label: null,
            rawResponse: $res['xml'],
        );
    }

    private function trackShipmentSoap(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $ref = ($referenceId !== null && trim($referenceId) !== '') ? trim($referenceId) : trim($trackingNumber);
        if ($ref === '') {
            throw new CarrierException('Takip numarası veya referans numarası boş olamaz.', self::CARRIER_CODE);
        }

        $e = static fn (string $v): string => SoapHelper::escapeXml($v);
        $user = trim((string) ($this->config['customer_number'] ?? ''));
        $pass = (string) ($this->config['password'] ?? '');

        $bodyXml = '<KargoTakipByReferans xmlns="' . self::SOAP_NS . '">'
            . '<pKullanici>' . $e($user) . '</pKullanici>'
            . '<pSifre>' . $e($pass) . '</pSifre>'
            . '<pReferansId>' . $e($ref) . '</pReferansId>'
            . '</KargoTakipByReferans>';

        $res = $this->soapCall('KargoTakipByReferans', $bodyXml);
        $parsed = $this->parseSoapTrackingXml($res['simpleXml'], $ref);

        if ($parsed['events'] === [] && $parsed['status'] === ShipmentStatus::Unknown) {
            $fallbackXml = '<KargoBilgileriByReferans xmlns="' . self::SOAP_NS . '">'
                . '<pMusteriNo>' . $e($user) . '</pMusteriNo>'
                . '<pSifre>' . $e($pass) . '</pSifre>'
                . '<pSiparisNo>' . $e($ref) . '</pSiparisNo>'
                . '<pGonderiNo>' . $e(trim($trackingNumber)) . '</pGonderiNo>'
                . '<pFaturaSeri></pFaturaSeri>'
                . '<pFaturaNo></pFaturaNo>'
                . '<pIrsaliyeNo></pIrsaliyeNo>'
                . '<pEFaturaNo></pEFaturaNo>'
                . '<pRaporType>XML</pRaporType>'
                . '</KargoBilgileriByReferans>';

            try {
                $fbRes = $this->soapCall('KargoBilgileriByReferans', $fallbackXml);
                $fbParsed = $this->parseSoapTrackingXml($fbRes['simpleXml'], $ref);
                if ($fbParsed['events'] !== [] || $fbParsed['status'] !== ShipmentStatus::Unknown) {
                    $parsed = $fbParsed;
                    $res = $fbRes;
                }
            } catch (CarrierException) {
                // Keep primary response if fallback fails
            }
        }

        $finalTracking = $parsed['trackingNumber'];

        return new TrackingResult(
            trackingNumber: $finalTracking,
            status: $parsed['status'],
            statusDescription: $parsed['statusDescription'],
            events: $parsed['events'],
            trackingUrl: $finalTracking !== '' ? $this->getPublicTrackingUrl($finalTracking) : null,
            rawResponse: $res['xml'],
        );
    }

    /**
     * @return array{trackingNumber: string, status: ShipmentStatus, statusDescription: string, events: list<TrackingEventDto>}
     */
    private function parseSoapTrackingXml(\SimpleXMLElement $root, string $fallbackTracking): array
    {
        $rows = [];
        foreach (['Table', 'Table1', 'Row'] as $rowTag) {
            $found = SoapHelper::findAllByLocalName($root, $rowTag);
            if ($found !== []) {
                $rows = $found;
                break;
            }
        }

        $events = [];
        $trackingNo = '';
        $lastRawStatus = '';
        $lastDescription = '';

        foreach ($rows as $row) {
            $gonderiNo = trim((string) (
                SoapHelper::findFirstText($row, 'GONDERI_NO')
                ?? SoapHelper::findFirstText($row, 'KARGO_NO')
                ?? SoapHelper::findFirstText($row, 'TAKIP_NO')
                ?? ''
            ));
            if ($gonderiNo !== '') {
                $trackingNo = $gonderiNo;
            }

            $rawStatus = trim((string) (
                SoapHelper::findFirstText($row, 'DURUM')
                ?? SoapHelper::findFirstText($row, 'SON_DURUM')
                ?? SoapHelper::findFirstText($row, 'EVENT_STATUS')
                ?? SoapHelper::findFirstText($row, 'KARGO_STATU')
                ?? SoapHelper::findFirstText($row, 'STATU')
                ?? ''
            ));
            $desc = trim((string) (
                SoapHelper::findFirstText($row, 'ACIKLAMA')
                ?? SoapHelper::findFirstText($row, 'HAREKET_ACIKLAMA')
                ?? SoapHelper::findFirstText($row, 'DESCRIPTION')
                ?? $rawStatus
            ));
            $rawDate = trim((string) (
                SoapHelper::findFirstText($row, 'ISLEM_TARIHI')
                ?? SoapHelper::findFirstText($row, 'TARIH')
                ?? SoapHelper::findFirstText($row, 'TESLIM_TARIHI')
                ?? ''
            ));
            $location = trim((string) (
                SoapHelper::findFirstText($row, 'SUBE')
                ?? SoapHelper::findFirstText($row, 'SUBE_ADI')
                ?? SoapHelper::findFirstText($row, 'BIRIM')
                ?? ''
            ));

            if ($rawStatus === '' && $desc === '' && $rawDate === '') {
                continue;
            }

            $parsedDate = TurkishNormalizer::parseDate($rawDate);
            $events[] = new TrackingEventDto(
                timestamp: $parsedDate !== '' ? $parsedDate : $rawDate,
                description: $desc !== '' ? $desc : 'Kargo hareketi',
                location: $location,
                rawStatus: $rawStatus,
            );

            if ($rawStatus !== '') {
                $lastRawStatus = $rawStatus;
            }
            if ($desc !== '') {
                $lastDescription = $desc;
            }
        }

        $status = $lastRawStatus !== ''
            ? $this->mapMngSoapStatus($lastRawStatus)
            : ($lastDescription !== '' ? $this->mapMngSoapStatus($lastDescription) : ShipmentStatus::Unknown);

        return [
            'trackingNumber' => $trackingNo,
            'status' => $status,
            'statusDescription' => $lastDescription !== '' ? $lastDescription : $status->labelTr(),
            'events' => $events,
        ];
    }

    private function mapMngSoapStatus(string $raw): ShipmentStatus
    {
        $mapped = $this->mapMngStatus($raw);
        if ($mapped !== ShipmentStatus::Unknown) {
            return $mapped;
        }

        $folded = TurkishNormalizer::fold($raw);
        if (str_contains($folded, 'teslimedilemedi') || str_contains($folded, 'problem') || str_contains($folded, 'hasar')) {
            return ShipmentStatus::Exception;
        }
        if (str_contains($folded, 'teslim')) {
            return ShipmentStatus::Delivered;
        }
        if (str_contains($folded, 'iade') || str_contains($folded, 'gerigeliyor')) {
            return ShipmentStatus::Returned;
        }
        if (str_contains($folded, 'iptal')) {
            return ShipmentStatus::Cancelled;
        }
        if (str_contains($folded, 'dagitim') || str_contains($folded, 'kurye')) {
            return ShipmentStatus::OutForDelivery;
        }
        if (str_contains($folded, 'transfer') || str_contains($folded, 'aktarma') || str_contains($folded, 'yolda') || str_contains($folded, 'sube')) {
            return ShipmentStatus::InTransit;
        }
        if (str_contains($folded, 'hazir') || str_contains($folded, 'kayit') || str_contains($folded, 'kabul')) {
            return ShipmentStatus::Created;
        }

        return ShipmentStatus::Unknown;
    }

    private function cancelShipmentSoap(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $ref = ($referenceId !== null && trim($referenceId) !== '') ? trim($referenceId) : trim($trackingNumber);
        if ($ref === '') {
            throw new CarrierException('İptal işlemi için sipariş/referans numarası gereklidir.', self::CARRIER_CODE);
        }

        $e = static fn (string $v): string => SoapHelper::escapeXml($v);
        $user = trim((string) ($this->config['customer_number'] ?? ''));
        $pass = (string) ($this->config['password'] ?? '');

        $bodyXml = '<MusteriSiparisIptal xmlns="' . self::SOAP_NS . '">'
            . '<pKullaniciAdi>' . $e($user) . '</pKullaniciAdi>'
            . '<pSifre>' . $e($pass) . '</pSifre>'
            . '<pMusteriSiparisNo>' . $e($ref) . '</pMusteriSiparisNo>'
            . '<pSiparisTarihi>' . $e(date('d.m.Y')) . '</pSiparisTarihi>'
            . '</MusteriSiparisIptal>';

        $res = $this->soapCall('MusteriSiparisIptal', $bodyXml);
        $resultText = trim((string) (SoapHelper::findFirstText($res['simpleXml'], 'MusteriSiparisIptalResult') ?? ''));
        $wsError = trim((string) (SoapHelper::findFirstText($res['simpleXml'], 'pWsError') ?? ''));

        $cancelled = ($resultText === '1') && ($wsError === '');
        $msg = $cancelled
            ? 'DHL Kargo (MNG SOAP) gönderisi iptal edildi.'
            : ($wsError !== '' ? $wsError : ($resultText !== '' ? $resultText : 'Gönderi iptal edilemedi.'));

        return new CancelResult(
            trackingNumber: $ref,
            cancelled: $cancelled,
            message: $msg,
            rawResponse: $res['xml'],
        );
    }
}
