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
use MeyiLNET\TurkeyCargo\Support\TurkishNormalizer;

final class HepsiJetDriver implements CarrierDriverInterface
{
    private const CODE = 'hepsijet';
    private const SANDBOX_BASE_URL = 'https://integration-apitest.hepsijet.com';
    private const PRODUCTION_BASE_URL = 'https://integration.hepsijet.com';
    private const TOKEN_TTL_SECONDS = 3000;

    private readonly HttpClient $http;
    private ?string $cachedToken = null;
    private int $cachedTokenExpiresAt = 0;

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
        return self::CODE;
    }

    public function getDisplayName(): string
    {
        return 'HepsiJet';
    }

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        return [
            'create'    => true,
            'label_zpl' => true,
            'label_pdf' => false,
            'track'     => true,
            'cancel'    => true,
        ];
    }

    public function getPublicTrackingUrl(string $trackingNumber): ?string
    {
        $trimmed = trim($trackingNumber);
        if ($trimmed === '') {
            return null;
        }

        return 'https://www.hepsijet.com/gonderi-takibi/' . rawurlencode($trimmed);
    }

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array
    {
        $errors = [];

        if ($this->configString('username') === '') {
            $errors[] = 'HepsiJet kullanıcı adı (username) boş bırakılamaz.';
        }

        if ($this->configString('password') === '') {
            $errors[] = 'HepsiJet şifresi (password) boş bırakılamaz.';
        }

        if ($this->configString('company_name') === '') {
            $errors[] = 'HepsiJet şirket adı (company_name) boş bırakılamaz.';
        }

        return [
            'valid'  => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{ok: bool, message: string, http_status: ?int}
     */
    public function testConnection(): array
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            return [
                'ok'          => false,
                'message'     => implode(' ', $validation['errors']),
                'http_status' => null,
            ];
        }

        try {
            $this->getToken(true);

            return [
                'ok'          => true,
                'message'     => 'HepsiJet bağlantısı başarılı (X-Auth-Token alındı).',
                'http_status' => 200,
            ];
        } catch (CarrierException $e) {
            return [
                'ok'          => false,
                'message'     => $e->getMessage(),
                'http_status' => $e->getHttpStatus(),
            ];
        }
    }

    public function getToken(bool $forceRefresh = false): string
    {
        $now = time();

        if (!$forceRefresh && $this->cachedToken !== null && $this->cachedToken !== '' && $this->cachedTokenExpiresAt > $now) {
            return $this->cachedToken;
        }

        $cachePath = $this->getTokenCachePath();
        if (!$forceRefresh) {
            $fileToken = $this->readTokenCache($cachePath, $now);
            if ($fileToken !== null) {
                $this->cachedToken = $fileToken['token'];
                $this->cachedTokenExpiresAt = $fileToken['expires_at'];

                return $this->cachedToken;
            }
        }

        $username = $this->configString('username');
        $password = $this->configString('password');
        if ($username === '' || $password === '') {
            throw new CarrierException(
                'HepsiJet kimlik doğrulaması için kullanıcı adı ve şifre gereklidir.',
                self::CODE,
            );
        }

        $url = $this->getBaseUrl() . '/auth/getToken';
        $headers = [
            'Authorization' => 'Basic ' . base64_encode("{$username}:{$password}"),
            'Accept'        => 'application/json',
        ];

        $response = $this->sendJson('GET', $url, $headers, null);
        $json = $response['json'];
        $status = is_array($json) ? strtoupper(trim((string) ($json['status'] ?? ''))) : '';
        $token = is_array($json) && is_array($json['data'] ?? null)
            ? trim((string) ($json['data']['token'] ?? ''))
            : '';

        if ($response['status'] < 200 || $response['status'] >= 300 || $status !== 'OK' || $token === '') {
            $apiMessage = $this->extractApiMessage($json, 'HepsiJet X-Auth-Token alınamadı.');
            throw new CarrierException(
                $apiMessage,
                self::CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
            );
        }

        $expiresAt = $now + self::TOKEN_TTL_SECONDS;
        $this->cachedToken = $token;
        $this->cachedTokenExpiresAt = $expiresAt;
        $this->writeTokenCache($cachePath, $token, $expiresAt);

        return $token;
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->assertConfigValid();

        $firstName = trim($request->receiver->firstName);
        $lastName = trim($request->receiver->lastName);
        if ($firstName === '' || $lastName === '') {
            $split = TurkishNormalizer::splitFullName($request->receiver->fullName);
            if ($firstName === '') {
                $firstName = $split['first'];
            }
            if ($lastName === '') {
                $lastName = $split['last'];
            }
        }

        $phone = TurkishNormalizer::normalizePhone($request->receiver->phone);
        $companyName = $this->configString('company_name');
        $shortCode = $this->configString('company_short_code');
        if ($shortCode === '') {
            $ascii = (string) preg_replace('/[^A-Za-z0-9]/', '', TurkishNormalizer::transliterateAscii($companyName));
            $shortCode = strtoupper(substr($ascii !== '' ? $ascii : 'COMPANY', 0, 10));
        }

        $senderAddressId = $this->configString('sender_address_id');
        if ($senderAddressId === '') {
            $senderAddressId = 'SENDER-MAIN';
        }

        $deliverySlotId = $this->configString('delivery_slot_id', '0');
        $deliveryType = $this->configString('delivery_type', 'RETAIL');
        $productCode = $this->configString('product_code', 'HX_STD');

        $senderNeighborhood = trim($request->sender->neighborhood);
        if ($senderNeighborhood === '') {
            $senderNeighborhood = trim($request->sender->district);
        }

        $receiverNeighborhood = trim($request->receiver->neighborhood);
        if ($receiverNeighborhood === '') {
            $receiverNeighborhood = trim($request->receiver->district);
        }

        $desi = $request->parcel->desi > 0 ? round($request->parcel->desi, 2) : 1.0;

        $payload = [
            'company' => [
                'name'             => $companyName,
                'abbreviationCode' => $shortCode,
            ],
            'delivery' => [
                'customerDeliveryNo'   => $request->referenceId,
                'customerOrderId'      => $request->orderNumber,
                'totalParcels'         => max(1, $request->parcel->pieceCount),
                'desi'                 => $desi,
                'deliverySlotOriginal' => $deliverySlotId,
                'deliveryType'         => $deliveryType,
                'product'              => [
                    'productCode' => $productCode,
                ],
                'receiver' => [
                    'companyCustomerId' => 'CUST-' . $request->orderId,
                    'firstName'         => $firstName,
                    'lastName'          => $lastName,
                    'phone1'            => $phone,
                    'email'             => trim($request->receiver->email),
                ],
                'senderAddress' => [
                    'companyAddressId' => $senderAddressId,
                    'country'          => ['name' => 'Türkiye'],
                    'city'             => ['name' => trim($request->sender->city)],
                    'town'             => ['name' => trim($request->sender->district)],
                    'district'         => ['name' => $senderNeighborhood],
                    'addressLine1'     => trim($request->sender->addressLine),
                ],
                'recipientAddress' => [
                    'companyAddressId' => 'REC-' . $request->orderId,
                    'country'          => ['name' => 'Türkiye'],
                    'city'             => ['name' => trim($request->receiver->city)],
                    'town'             => ['name' => trim($request->receiver->district)],
                    'district'         => ['name' => $receiverNeighborhood],
                    'addressLine1'     => trim($request->receiver->addressLine),
                ],
            ],
        ];

        $response = $this->requestAuthenticated('POST', '/rest/delivery/sendDeliveryOrderEnhanced', $payload);
        $json = $response['json'];
        $apiStatus = is_array($json) ? strtoupper(trim((string) ($json['status'] ?? ''))) : '';

        if ($response['status'] < 200 || $response['status'] >= 300 || $apiStatus !== 'OK') {
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            throw new CarrierException(
                $this->extractApiMessage($json, 'HepsiJet gönderisi oluşturulamadı.'),
                self::CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                HttpClient::redactPayload($encodedPayload !== false ? $encodedPayload : null),
            );
        }

        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $customerDeliveryNo = trim((string) ($data['customerDeliveryNo'] ?? $request->referenceId));
        if ($customerDeliveryNo === '') {
            $customerDeliveryNo = $request->referenceId;
        }

        $barcode = trim((string) ($data['barcode'] ?? ''));
        if ($barcode === '') {
            $barcode = $customerDeliveryNo;
        }

        $zplContent = $this->extractZplFromData($data);
        $label = $zplContent !== null
            ? new LabelResult('zpl', $zplContent, $barcode, 'zpl')
            : null;

        return new ShipmentResult(
            carrierShipmentId: $customerDeliveryNo,
            referenceId: $request->referenceId,
            trackingNumber: $barcode,
            barcodeValue: $barcode,
            trackingUrl: $this->getPublicTrackingUrl($barcode),
            label: $label,
            rawResponse: $json ?? $response['body'],
        );
    }

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult
    {
        $this->assertConfigValid();

        $barcode = trim($carrierShipmentId !== null && trim($carrierShipmentId) !== '' ? $carrierShipmentId : $referenceId);
        if ($barcode === '') {
            return null;
        }

        $pieces = max(1, $pieceCount);
        $encodedBarcode = rawurlencode($barcode);

        $response = $this->requestAuthenticated('GET', "/delivery/generateZplBarcode/{$encodedBarcode}/{$pieces}");
        if ($response['status'] === 404) {
            $response = $this->requestAuthenticated('GET', "/rest/delivery/generateZplBarcode/{$encodedBarcode}/{$pieces}");
        }

        $json = $response['json'];
        $apiStatus = is_array($json) && isset($json['status'])
            ? strtoupper(trim((string) $json['status']))
            : 'OK';

        if ($response['status'] < 200 || $response['status'] >= 300 || $apiStatus !== 'OK') {
            throw new CarrierException(
                $this->extractApiMessage($json, 'HepsiJet ZPL etiketi alınamadı.'),
                self::CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
            );
        }

        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : (is_array($json) ? $json : []);
        $zplContent = $this->extractZplFromData($data);
        if ($zplContent === null) {
            return null;
        }

        return new LabelResult('zpl', $zplContent, $barcode, 'zpl');
    }

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $this->assertConfigValid();

        $deliveryNo = trim($referenceId !== null && trim($referenceId) !== '' ? $referenceId : $trackingNumber);
        if ($deliveryNo === '') {
            throw new CarrierException('Takip numarası veya referans numarası boş bırakılamaz.', self::CODE);
        }

        $payload = [
            'deliveries' => [
                ['customerDeliveryNo' => $deliveryNo],
            ],
        ];

        $response = $this->requestAuthenticated('POST', '/rest/deliveryTransaction/getDeliveryTracking', $payload);
        $json = $response['json'];
        $apiStatus = is_array($json) && isset($json['status'])
            ? strtoupper(trim((string) $json['status']))
            : 'OK';

        if ($response['status'] < 200 || $response['status'] >= 300 || $apiStatus !== 'OK') {
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            throw new CarrierException(
                $this->extractApiMessage($json, 'HepsiJet gönderi takibi sorgulanamadı.'),
                self::CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                HttpClient::redactPayload($encodedPayload !== false ? $encodedPayload : null),
            );
        }

        $data = is_array($json) ? ($json['data'] ?? null) : null;
        $entry = null;
        if (is_array($data)) {
            if (isset($data[0]) && is_array($data[0])) {
                $entry = $data[0];
            } elseif (isset($data['deliveryStatus']) || isset($data['transactions'])) {
                $entry = $data;
            }
        }

        $resolvedTracking = trim($trackingNumber) !== '' ? trim($trackingNumber) : $deliveryNo;

        if ($entry === null) {
            return new TrackingResult(
                trackingNumber: $resolvedTracking,
                status: ShipmentStatus::Unknown,
                statusDescription: 'Gönderi hareketi bulunamadı.',
                events: [],
                trackingUrl: $this->getPublicTrackingUrl($resolvedTracking),
                rawResponse: $json ?? $response['body'],
            );
        }

        $entryBarcode = trim((string) ($entry['barcode'] ?? ''));
        if ($entryBarcode !== '') {
            $resolvedTracking = $entryBarcode;
        }

        $rawDeliveryStatus = trim((string) ($entry['deliveryStatus'] ?? ''));
        $status = $this->mapStatus($rawDeliveryStatus);

        $events = [];
        $transactions = is_array($entry['transactions'] ?? null) ? $entry['transactions'] : [];
        foreach ($transactions as $tx) {
            if (!is_array($tx)) {
                continue;
            }

            $rawDate = trim((string) ($tx['transactionDateTime'] ?? $tx['date'] ?? ''));
            $parsedDate = TurkishNormalizer::parseDate($rawDate);
            $timestamp = $parsedDate !== '' ? $parsedDate : $rawDate;

            $txRawStatus = trim((string) ($tx['deliveryStatus'] ?? $tx['transactionType'] ?? ''));
            $description = trim((string) ($tx['transaction'] ?? $tx['description'] ?? $txRawStatus));
            $location = trim((string) ($tx['location'] ?? $tx['branchName'] ?? $tx['hubName'] ?? ''));

            $events[] = new TrackingEventDto(
                timestamp: $timestamp,
                description: $description,
                location: $location,
                rawStatus: $txRawStatus,
            );
        }

        $statusDescription = $status->labelTr();
        if ($events !== []) {
            $lastEvent = $events[array_key_last($events)];
            if ($lastEvent->description !== '') {
                $statusDescription = $lastEvent->description;
            }
            if ($status === ShipmentStatus::Unknown && $lastEvent->rawStatus !== '') {
                $status = $this->mapStatus($lastEvent->rawStatus);
            }
        }

        return new TrackingResult(
            trackingNumber: $resolvedTracking,
            status: $status,
            statusDescription: $statusDescription,
            events: $events,
            trackingUrl: $this->getPublicTrackingUrl($resolvedTracking),
            rawResponse: $json ?? $response['body'],
        );
    }

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $this->assertConfigValid();

        $deliveryNo = trim($referenceId !== null && trim($referenceId) !== '' ? $referenceId : $trackingNumber);
        if ($deliveryNo === '') {
            throw new CarrierException('İptal edilecek gönderi numarası boş bırakılamaz.', self::CODE);
        }

        $payload = ['deleteReason' => 'Sipariş iptali'];
        $path = '/rest/delivery/deleteDeliveryOrder/' . rawurlencode($deliveryNo);
        $response = $this->requestAuthenticated('POST', $path, $payload);
        $json = $response['json'];
        $apiStatus = is_array($json) ? strtoupper(trim((string) ($json['status'] ?? ''))) : '';

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            throw new CarrierException(
                $this->extractApiMessage($json, 'HepsiJet gönderisi iptal edilemedi.'),
                self::CODE,
                $response['status'],
                HttpClient::redactPayload($response['body']),
                HttpClient::redactPayload($encodedPayload !== false ? $encodedPayload : null),
            );
        }

        if ($apiStatus !== 'OK') {
            return new CancelResult(
                trackingNumber: $deliveryNo,
                cancelled: false,
                message: $this->extractApiMessage($json, 'HepsiJet gönderisi iptal edilemedi.'),
                rawResponse: $json ?? $response['body'],
            );
        }

        $message = $this->extractApiMessage($json, 'HepsiJet gönderisi iptal edildi.');

        return new CancelResult(
            trackingNumber: $deliveryNo,
            cancelled: true,
            message: $message,
            rawResponse: $json ?? $response['body'],
        );
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    private function requestAuthenticated(string $method, string $path, ?array $payload = null, int $timeout = 25): array
    {
        $url = $this->getBaseUrl() . '/' . ltrim($path, '/');
        $token = $this->getToken(false);

        $response = $this->sendJson(
            $method,
            $url,
            [
                'X-Auth-Token' => $token,
                'Accept'       => 'application/json',
            ],
            $payload,
            $timeout,
        );

        if ($response['status'] === 401) {
            $refreshedToken = $this->getToken(true);
            $response = $this->sendJson(
                $method,
                $url,
                [
                    'X-Auth-Token' => $refreshedToken,
                    'Accept'       => 'application/json',
                ],
                $payload,
                $timeout,
            );
        }

        return $response;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    private function sendJson(
        string $method,
        string $url,
        array $headers,
        ?array $payload = null,
        int $timeout = 25,
    ): array {
        try {
            return $this->http->requestJson($method, $url, $headers, $payload, $timeout);
        } catch (CarrierException $e) {
            if ($e->getCarrierCode() === self::CODE) {
                throw $e;
            }

            throw new CarrierException(
                $e->getMessage(),
                self::CODE,
                $e->getHttpStatus(),
                $e->getRawResponse(),
                $e->getRequestPayload(),
                $e->getCode(),
                $e,
            );
        }
    }

    private function getBaseUrl(): string
    {
        $custom = $this->configString('custom_base_url');
        if ($custom !== '') {
            return rtrim($custom, '/');
        }

        $env = strtolower($this->configString('environment', 'sandbox'));
        if (in_array($env, ['production', 'prod', 'live'], true)) {
            return self::PRODUCTION_BASE_URL;
        }

        return self::SANDBOX_BASE_URL;
    }

    private function getTokenCachePath(): string
    {
        $hashKey = substr(hash('sha256', $this->getBaseUrl() . '|' . $this->configString('username')), 0, 16);
        $configured = $this->configString('cache_dir');
        $baseDir = $configured !== ''
            ? rtrim($configured, '/\\')
            : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'turkey-cargo-php-cache';

        return $baseDir . DIRECTORY_SEPARATOR . "shipping_hepsijet_token_{$hashKey}.json";
    }

    /**
     * @return array{token: string, expires_at: int}|null
     */
    private function readTokenCache(string $cachePath, int $now): ?array
    {
        if (!is_file($cachePath) || !is_readable($cachePath)) {
            return null;
        }

        $raw = file_get_contents($cachePath);
        if ($raw === false || trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        $token = trim((string) ($decoded['token'] ?? ''));
        $expiresAt = (int) ($decoded['expires_at'] ?? 0);
        if ($token === '' || $expiresAt <= $now) {
            return null;
        }

        return [
            'token'      => $token,
            'expires_at' => $expiresAt,
        ];
    }

    private function writeTokenCache(string $cachePath, string $token, int $expiresAt): void
    {
        $dir = dirname($cachePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (!is_dir($dir) || !is_writable($dir)) {
            return;
        }

        $encoded = json_encode(
            ['token' => $token, 'expires_at' => $expiresAt],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
        if ($encoded === false) {
            return;
        }

        file_put_contents($cachePath, $encoded, LOCK_EX);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function extractZplFromData(array $data): ?string
    {
        $chunks = [];

        foreach (['zplBarcodeDTOList', 'zplBarcodeList'] as $listKey) {
            $list = $data[$listKey] ?? null;
            if (!is_array($list)) {
                continue;
            }

            foreach ($list as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $chunks[] = trim($item);
                } elseif (is_array($item)) {
                    $zpl = trim((string) ($item['zplBarcode'] ?? $item['zpl'] ?? ''));
                    if ($zpl !== '') {
                        $chunks[] = $zpl;
                    }
                }
            }

            if ($chunks !== []) {
                return implode("\n", $chunks);
            }
        }

        $single = trim((string) ($data['zplBarcode'] ?? ''));

        return $single !== '' ? $single : null;
    }

    private function mapStatus(string $rawStatus): ShipmentStatus
    {
        $normalized = strtoupper(trim($rawStatus));
        if ($normalized === '') {
            return ShipmentStatus::Unknown;
        }

        return match ($normalized) {
            'WAITING', 'ACCEPTED', 'CREATED' => ShipmentStatus::Created,
            'PICKED_UP', 'IN_TRANSFER', 'ARRIVED_HUB', 'TRANSFER' => ShipmentStatus::InTransit,
            'DISTRIBUTION', 'OUT_FOR_DELIVERY', 'COURIER' => ShipmentStatus::OutForDelivery,
            'DELIVERED' => ShipmentStatus::Delivered,
            'CANCELLED', 'CANCELED' => ShipmentStatus::Cancelled,
            'RETURNED' => ShipmentStatus::Returned,
            'UNDELIVERED', 'PROBLEM' => ShipmentStatus::Exception,
            default => ShipmentStatus::fromString($normalized),
        };
    }

    private function extractApiMessage(mixed $json, string $fallback): string
    {
        if (is_array($json)) {
            $message = trim((string) ($json['message'] ?? $json['error'] ?? $json['detail'] ?? ''));
            if ($message !== '') {
                return $message;
            }
        }

        return $fallback;
    }

    private function assertConfigValid(): void
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            throw new CarrierException(implode(' ', $validation['errors']), self::CODE);
        }
    }

    private function configString(string $key, string $default = ''): string
    {
        $val = trim((string) ($this->config[$key] ?? ''));

        return $val !== '' ? $val : $default;
    }
}
