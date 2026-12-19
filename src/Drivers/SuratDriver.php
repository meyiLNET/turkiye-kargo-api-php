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
use SimpleXMLElement;
use Throwable;

final class SuratDriver implements CarrierDriverInterface
{
    private const CARRIER_CODE = 'surat';
    private const SOAP_NS = 'http://tempuri.org/';
    private const SANDBOX_ENDPOINT = 'https://prova.suratkargo.com.tr/services.asmx';
    private const PRODUCTION_ENDPOINT = 'https://webservices.suratkargo.com.tr/services.asmx';
    private const PUBLIC_TRACKING_BASE = 'https://www.suratkargo.com.tr/KargoTakip/?kargotakipno=';

    private const METHOD_CREATE_DEFAULT = 'GonderiyiKargoyaGonderYeni';
    private const METHOD_CREATE_ORTAK_BARKOD = 'OrtakBarkodOlustur';

    private readonly HttpClient $http;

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
        return 'Sürat Kargo';
    }

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array
    {
        return [
            'create'    => true,
            'label_zpl' => false,
            'label_pdf' => false,
            'track'     => true,
            'cancel'    => true,
        ];
    }

    public function getPublicTrackingUrl(string $trackingNumber): ?string
    {
        $clean = trim($trackingNumber);
        if ($clean === '') {
            return null;
        }

        return self::PUBLIC_TRACKING_BASE . rawurlencode($clean);
    }

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array
    {
        $errors = [];

        if ($this->getUsername() === '') {
            $errors[] = 'Sürat Kargo kullanıcı adı (username) zorunludur.';
        }

        if ($this->getPassword() === '') {
            $errors[] = 'Sürat Kargo şifresi (password) zorunludur.';
        }

        return [
            'valid'  => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{ok: bool, message: string, details?: array<string, mixed>}
     */
    public function testConnection(): array
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            return [
                'ok'      => false,
                'message' => implode(' ', $validation['errors']),
                'details' => ['errors' => $validation['errors']],
            ];
        }

        $endpoint = $this->getEndpoint();

        try {
            $response = $this->callWebSiparisKodu('CONN-TEST-0');
        } catch (CarrierException $e) {
            return [
                'ok'      => false,
                'message' => 'Sürat Kargo bağlantısı başarısız: ' . $e->getMessage(),
                'details' => [
                    'endpoint'    => $endpoint,
                    'http_status' => $e->getHttpStatus(),
                ],
            ];
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Sürat Kargo bağlantısı sırasında beklenmeyen hata: ' . $e->getMessage(),
                'details' => ['endpoint' => $endpoint],
            ];
        }

        $resultText = trim((string) (SoapHelper::findFirstText($response['simpleXml'], 'WebSiparisKoduResult') ?? ''));

        if ($this->isCredentialRejection($resultText)) {
            return [
                'ok'      => false,
                'message' => 'Sürat Kargo kimlik doğrulama reddedildi: ' . $resultText,
                'details' => [
                    'endpoint' => $endpoint,
                    'response' => $resultText,
                ],
            ];
        }

        return [
            'ok'      => true,
            'message' => 'Sürat Kargo servisine başarıyla bağlanıldı.',
            'details' => [
                'endpoint'    => $endpoint,
                'environment' => $this->getEnvironment(),
                'response'    => $resultText,
            ],
        ];
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->assertValidConfig();

        $method = $this->resolveCreateMethod();
        $gonderiXml = $this->buildGonderiXml($request);

        $bodyXml = sprintf(
            '<tem:%1$s xmlns:tem="%2$s">'
            . '<tem:KullaniciAdi>%3$s</tem:KullaniciAdi>'
            . '<tem:Sifre>%4$s</tem:Sifre>'
            . '<tem:Gonderi>%5$s</tem:Gonderi>'
            . '</tem:%1$s>',
            $method,
            self::SOAP_NS,
            SoapHelper::escapeXml($this->getUsername()),
            SoapHelper::escapeXml($this->getPassword()),
            $gonderiXml,
        );

        $response = $this->callSoap($method, $bodyXml);
        $simpleXml = $response['simpleXml'];

        if ($method === self::METHOD_CREATE_ORTAK_BARKOD) {
            return $this->parseOrtakBarkodResponse($simpleXml, $request, $response['xml'], $response['status'], $bodyXml);
        }

        return $this->parseGonderiyiKargoyaGonderResponse($simpleXml, $request, $response['xml'], $response['status'], $bodyXml);
    }

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult
    {
        return null;
    }

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $this->assertValidConfig();

        $cleanTracking = trim($trackingNumber);
        $cleanRef = trim((string) ($referenceId ?? ''));
        $primaryCode = $cleanRef !== '' ? $cleanRef : $cleanTracking;

        if ($primaryCode === '') {
            throw new CarrierException(
                'Sürat Kargo takip sorgusu için takip numarası veya referans kodu gereklidir.',
                self::CARRIER_CODE,
            );
        }

        $primaryResultText = '';
        $rawResponse = '';
        $primaryException = null;

        try {
            $primaryResponse = $this->callWebSiparisKodu($primaryCode);
            $rawResponse = $primaryResponse['xml'];
            $primaryResultText = trim((string) (SoapHelper::findFirstText($primaryResponse['simpleXml'], 'WebSiparisKoduResult') ?? ''));
        } catch (CarrierException $e) {
            $primaryException = $e;
        }

        $parsed = $this->parseTrackingPayload($primaryResultText, $cleanTracking !== '' ? $cleanTracking : $primaryCode);

        $needsFallback = $primaryResultText === ''
            || ($parsed['status'] === ShipmentStatus::Unknown && $parsed['events'] === []);

        if ($needsFallback) {
            $fallbackCode = $cleanTracking !== '' ? $cleanTracking : $primaryCode;

            try {
                $fallbackResponse = $this->callKargoTakipHareketDetayli($fallbackCode);
                $fallbackText = trim((string) (SoapHelper::findFirstText($fallbackResponse['simpleXml'], 'KargoTakipHareketDetayliResult') ?? ''));

                if ($fallbackText !== '') {
                    $fallbackParsed = $this->parseTrackingPayload($fallbackText, $fallbackCode);
                    if (
                        $fallbackParsed['events'] !== []
                        || $fallbackParsed['status'] !== ShipmentStatus::Unknown
                        || $primaryResultText === ''
                    ) {
                        $parsed = $fallbackParsed;
                        $rawResponse = $fallbackResponse['xml'];
                    }
                }
            } catch (CarrierException $fallbackException) {
                if ($primaryException !== null) {
                    throw $primaryException;
                }
            }
        } elseif ($primaryException !== null) {
            throw $primaryException;
        }

        $resolvedTrackingNo = $parsed['tracking_number'] !== ''
            ? $parsed['tracking_number']
            : ($cleanTracking !== '' ? $cleanTracking : $primaryCode);

        return new TrackingResult(
            trackingNumber: $resolvedTrackingNo,
            status: $parsed['status'],
            statusDescription: $parsed['status_description'],
            events: $parsed['events'],
            trackingUrl: $this->getPublicTrackingUrl($resolvedTrackingNo),
            rawResponse: $rawResponse,
        );
    }

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $this->assertValidConfig();

        $cleanTracking = trim($trackingNumber);
        $cleanRef = trim((string) ($referenceId ?? ''));
        $targetCode = $cleanRef !== '' ? $cleanRef : $cleanTracking;

        if ($targetCode === '') {
            throw new CarrierException(
                'Sürat Kargo gönderi iptali için takip numarası veya referans kodu gereklidir.',
                self::CARRIER_CODE,
            );
        }

        $bodyXml = sprintf(
            '<tem:GonderiGeriCek xmlns:tem="%s">'
            . '<tem:KullaniciAdi>%s</tem:KullaniciAdi>'
            . '<tem:Sifre>%s</tem:Sifre>'
            . '<tem:OzelKargoTakipNo>%s</tem:OzelKargoTakipNo>'
            . '<tem:IptalNeden>%s</tem:IptalNeden>'
            . '</tem:GonderiGeriCek>',
            self::SOAP_NS,
            SoapHelper::escapeXml($this->getUsername()),
            SoapHelper::escapeXml($this->getPassword()),
            SoapHelper::escapeXml($targetCode),
            SoapHelper::escapeXml('Siparis iptali'),
        );

        $response = $this->callSoap('GonderiGeriCek', $bodyXml);
        $resultText = trim((string) (SoapHelper::findFirstText($response['simpleXml'], 'GonderiGeriCekResult') ?? ''));

        $cancelled = !$this->containsErrorKeyword($resultText);
        $message = $resultText !== ''
            ? $resultText
            : ($cancelled ? 'Gönderi iptal edildi.' : 'Gönderi iptal edilemedi.');

        return new CancelResult(
            trackingNumber: $cleanTracking !== '' ? $cleanTracking : $targetCode,
            cancelled: $cancelled,
            message: $message,
            rawResponse: $response['xml'],
        );
    }

    private function buildGonderiXml(ShipmentRequest $request): string
    {
        $receiver = $request->receiver;
        $parcel = $request->parcel;

        $recipientName = trim($receiver->fullName) !== '' ? trim($receiver->fullName) : trim($receiver->companyName);
        $addressLine = trim($receiver->addressLine);
        if (trim($receiver->neighborhood) !== '' && !str_contains(TurkishNormalizer::fold($addressLine), TurkishNormalizer::fold($receiver->neighborhood))) {
            $addressLine = trim($receiver->neighborhood) . ' ' . $addressLine;
        }

        $phone = TurkishNormalizer::normalizePhone($receiver->phone);
        $kargoTuru = $this->getIntConfig('kargo_turu', 3);
        $odemeTipi = $request->paymentType === 'receiver' ? 2 : $this->getIntConfig('odeme_tipi', 1);
        $tasimaSekli = $this->getIntConfig('tasima_sekli', 1);
        $teslimSekli = $this->getIntConfig('teslim_sekli', 1);

        $pieceCount = max(1, $parcel->pieceCount);
        $desi = number_format(max(0.1, $parcel->desi), 2, '.', '');
        $weightKg = number_format(max(0.1, $parcel->weightKg), 2, '.', '');
        $content = trim($parcel->content) !== '' ? trim($parcel->content) : ('Siparis #' . $request->orderNumber);

        $isCod = $request->codAmount > 0.0;
        $codType = $isCod ? 1 : 0;
        $codAmount = $isCod ? number_format($request->codAmount, 2, '.', '') : '0';

        return ''
            . '<tem:KisiKurum>' . SoapHelper::escapeXml($recipientName) . '</tem:KisiKurum>'
            . '<tem:AliciAdresi>' . SoapHelper::escapeXml(trim($addressLine)) . '</tem:AliciAdresi>'
            . '<tem:Il>' . SoapHelper::escapeXml(trim($receiver->city)) . '</tem:Il>'
            . '<tem:Ilce>' . SoapHelper::escapeXml(trim($receiver->district)) . '</tem:Ilce>'
            . '<tem:TelefonCep>' . SoapHelper::escapeXml($phone) . '</tem:TelefonCep>'
            . '<tem:Email>' . SoapHelper::escapeXml(trim($receiver->email)) . '</tem:Email>'
            . '<tem:KargoTuru>' . $kargoTuru . '</tem:KargoTuru>'
            . '<tem:OdemeTipi>' . $odemeTipi . '</tem:OdemeTipi>'
            . '<tem:ReferansNo>' . SoapHelper::escapeXml($request->referenceId) . '</tem:ReferansNo>'
            . '<tem:OzelKargoTakipNo>' . SoapHelper::escapeXml($request->referenceId) . '</tem:OzelKargoTakipNo>'
            . '<tem:Adet>' . $pieceCount . '</tem:Adet>'
            . '<tem:BirimDesi>' . $desi . '</tem:BirimDesi>'
            . '<tem:BirimKg>' . $weightKg . '</tem:BirimKg>'
            . '<tem:KargoIcerigi>' . SoapHelper::escapeXml($content) . '</tem:KargoIcerigi>'
            . '<tem:KapidanOdemeTahsilatTipi>' . $codType . '</tem:KapidanOdemeTahsilatTipi>'
            . '<tem:KapidanOdemeTutari>' . $codAmount . '</tem:KapidanOdemeTutari>'
            . '<tem:TasimaSekli>' . $tasimaSekli . '</tem:TasimaSekli>'
            . '<tem:TeslimSekli>' . $teslimSekli . '</tem:TeslimSekli>';
    }

    private function parseOrtakBarkodResponse(
        SimpleXMLElement $simpleXml,
        ShipmentRequest $request,
        string $rawXml,
        int $httpStatus,
        string $bodyXml,
    ): ShipmentResult {
        $isErrorRaw = strtolower(trim((string) (SoapHelper::findFirstText($simpleXml, 'isError') ?? '')));
        $message = trim((string) (SoapHelper::findFirstText($simpleXml, 'Message') ?? ''));

        if ($isErrorRaw === 'true' || $isErrorRaw === '1') {
            throw new CarrierException(
                'Sürat Kargo gönderi oluşturma hatası: ' . ($message !== '' ? $message : 'Bilinmeyen hata'),
                self::CARRIER_CODE,
                $httpStatus,
                HttpClient::redactPayload($rawXml),
                HttpClient::redactPayload($bodyXml),
            );
        }

        $rawTracking = trim((string) (SoapHelper::findFirstText($simpleXml, 'KargoTakipNo') ?? ''));
        $barcode = trim((string) (SoapHelper::findFirstText($simpleXml, 'Barkod') ?? ''));

        $realTracking = ($rawTracking !== '' && $rawTracking !== $request->referenceId && $rawTracking !== $request->orderNumber)
            ? $rawTracking
            : '';
        if ($barcode === '') {
            $barcode = $realTracking !== '' ? $realTracking : $request->referenceId;
        }

        return new ShipmentResult(
            carrierShipmentId: $realTracking !== '' ? $realTracking : $request->referenceId,
            referenceId: $request->referenceId,
            trackingNumber: $realTracking,
            barcodeValue: $barcode,
            trackingUrl: $realTracking !== '' ? $this->getPublicTrackingUrl($realTracking) : null,
            label: null,
            rawResponse: $rawXml,
        );
    }

    private function parseGonderiyiKargoyaGonderResponse(
        SimpleXMLElement $simpleXml,
        ShipmentRequest $request,
        string $rawXml,
        int $httpStatus,
        string $bodyXml,
    ): ShipmentResult {
        $resultText = trim((string) (SoapHelper::findFirstText($simpleXml, 'GonderiyiKargoyaGonderYeniResult') ?? ''));
        $folded = TurkishNormalizer::fold($resultText);

        $isTamam = $folded === 'tamam';
        $isNumericCode = preg_match('/^\d{6,}$/', $resultText) === 1;

        if (!$isTamam && !$isNumericCode) {
            $errorDetail = $resultText !== '' ? $resultText : 'Boş yanıt döndü.';
            throw new CarrierException(
                'Sürat Kargo gönderi oluşturma hatası: ' . $errorDetail,
                self::CARRIER_CODE,
                $httpStatus,
                HttpClient::redactPayload($rawXml),
                HttpClient::redactPayload($bodyXml),
            );
        }

        $realTracking = $isNumericCode ? $resultText : '';
        $barcode = $realTracking !== '' ? $realTracking : $request->referenceId;

        return new ShipmentResult(
            carrierShipmentId: $barcode,
            referenceId: $request->referenceId,
            trackingNumber: $realTracking,
            barcodeValue: $barcode,
            trackingUrl: $realTracking !== '' ? $this->getPublicTrackingUrl($realTracking) : null,
            label: null,
            rawResponse: $rawXml,
        );
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function callWebSiparisKodu(string $webSiparisKodu): array
    {
        $bodyXml = sprintf(
            '<tem:WebSiparisKodu xmlns:tem="%s">'
            . '<tem:CariKodu>%s</tem:CariKodu>'
            . '<tem:WebPassword>%s</tem:WebPassword>'
            . '<tem:WebSiparisKodu>%s</tem:WebSiparisKodu>'
            . '</tem:WebSiparisKodu>',
            self::SOAP_NS,
            SoapHelper::escapeXml($this->getCustomerCode()),
            SoapHelper::escapeXml($this->getPassword()),
            SoapHelper::escapeXml($webSiparisKodu),
        );

        return $this->callSoap('WebSiparisKodu', $bodyXml);
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function callKargoTakipHareketDetayli(string $trackingNumber): array
    {
        $bodyXml = sprintf(
            '<tem:KargoTakipHareketDetayli xmlns:tem="%s">'
            . '<tem:CariKodu>%s</tem:CariKodu>'
            . '<tem:WebPassword>%s</tem:WebPassword>'
            . '<tem:TakipNo>%s</tem:TakipNo>'
            . '</tem:KargoTakipHareketDetayli>',
            self::SOAP_NS,
            SoapHelper::escapeXml($this->getCustomerCode()),
            SoapHelper::escapeXml($this->getPassword()),
            SoapHelper::escapeXml($trackingNumber),
        );

        return $this->callSoap('KargoTakipHareketDetayli', $bodyXml);
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function callSoap(string $operation, string $bodyXml): array
    {
        return SoapHelper::call(
            $this->http,
            $this->getEndpoint(),
            self::SOAP_NS . $operation,
            $bodyXml,
            self::CARRIER_CODE,
        );
    }

    /**
     * Resiliently parse Sürat Kargo tracking string (embedded XML, JSON, or plain text).
     *
     * @return array{
     *     tracking_number: string,
     *     status: ShipmentStatus,
     *     status_description: string,
     *     events: list<TrackingEventDto>
     * }
     */
    private function parseTrackingPayload(string $payload, string $fallbackTrackingNo): array
    {
        $trimmed = trim($payload);
        if ($trimmed === '') {
            return [
                'tracking_number'    => $fallbackTrackingNo,
                'status'             => ShipmentStatus::Unknown,
                'status_description' => '',
                'events'             => [],
            ];
        }

        $xmlRows = $this->tryParseEmbeddedXmlRows($trimmed);
        if ($xmlRows !== null) {
            return $this->buildTrackingFromRows($xmlRows, $fallbackTrackingNo);
        }

        $jsonRows = $this->tryParseJsonRows($trimmed);
        if ($jsonRows !== null) {
            return $this->buildTrackingFromRows($jsonRows, $fallbackTrackingNo);
        }

        $status = $this->mapTurkishStatus($trimmed);

        return [
            'tracking_number'    => $fallbackTrackingNo,
            'status'             => $status,
            'status_description' => $trimmed,
            'events'             => [],
        ];
    }

    /**
     * @return list<array<string, string>>|null
     */
    private function tryParseEmbeddedXmlRows(string $payload): ?array
    {
        $candidate = $payload;
        if (str_starts_with($candidate, '&lt;')) {
            $candidate = html_entity_decode($candidate, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        if (!str_starts_with($candidate, '<') && !str_contains($candidate, '<NewDataSet') && !str_contains($candidate, '<Table')) {
            return null;
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($candidate, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (!$xml instanceof SimpleXMLElement) {
            return null;
        }

        $nodes = SoapHelper::findAllByLocalName($xml, 'Table');
        if ($nodes === []) {
            foreach (['KargoHareket', 'Hareket', 'Row', 'Item'] as $tagName) {
                $nodes = SoapHelper::findAllByLocalName($xml, $tagName);
                if ($nodes !== []) {
                    break;
                }
            }
        }

        $rows = [];
        if ($nodes !== []) {
            foreach ($nodes as $node) {
                $row = $this->simpleXmlNodeToFlatMap($node);
                if ($row !== []) {
                    $rows[] = $row;
                }
            }
        } else {
            $rootRow = $this->simpleXmlNodeToFlatMap($xml);
            if ($rootRow !== []) {
                $rows[] = $rootRow;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function simpleXmlNodeToFlatMap(SimpleXMLElement $node): array
    {
        $map = [];
        foreach ($node->children() as $child) {
            $key = $child->getName();
            $val = trim((string) $child);
            if ($key !== '' && $val !== '') {
                $map[$key] = $val;
            }
        }

        return $map;
    }

    /**
     * @return list<array<string, string>>|null
     */
    private function tryParseJsonRows(string $payload): ?array
    {
        if (!str_starts_with($payload, '{') && !str_starts_with($payload, '[')) {
            return null;
        }

        $decoded = json_decode($payload, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }

        $rows = [];

        if (array_is_list($decoded)) {
            foreach ($decoded as $item) {
                if (is_array($item)) {
                    $flat = $this->flattenRowArray($item);
                    if ($flat !== []) {
                        $rows[] = $flat;
                    }
                }
            }

            return $rows;
        }

        foreach (['Table', 'Hareketler', 'Data', 'Result', 'Items', 'Events'] as $listKey) {
            if (isset($decoded[$listKey]) && is_array($decoded[$listKey])) {
                $sub = $decoded[$listKey];
                if (array_is_list($sub)) {
                    foreach ($sub as $item) {
                        if (is_array($item)) {
                            $flat = $this->flattenRowArray($item);
                            if ($flat !== []) {
                                $rows[] = $flat;
                            }
                        }
                    }
                } else {
                    $flat = $this->flattenRowArray($sub);
                    if ($flat !== []) {
                        $rows[] = $flat;
                    }
                }
            }
        }

        if ($rows === []) {
            $flat = $this->flattenRowArray($decoded);
            if ($flat !== []) {
                $rows[] = $flat;
            }
        }

        return $rows;
    }

    /**
     * @param array<mixed> $item
     * @return array<string, string>
     */
    private function flattenRowArray(array $item): array
    {
        $flat = [];
        foreach ($item as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (is_scalar($v)) {
                $str = trim((string) $v);
                if ($str !== '') {
                    $flat[$k] = $str;
                }
            }
        }

        return $flat;
    }

    /**
     * @param list<array<string, string>> $rows
     * @return array{
     *     tracking_number: string,
     *     status: ShipmentStatus,
     *     status_description: string,
     *     events: list<TrackingEventDto>
     * }
     */
    private function buildTrackingFromRows(array $rows, string $fallbackTrackingNo): array
    {
        $trackingNumber = $fallbackTrackingNo;
        $statusDescription = '';
        $events = [];

        foreach ($rows as $row) {
            $foundTracking = $this->pickField($row, ['TakipNo', 'KargoTakipNo', 'GonderiNo', 'Barkod', 'TrackingNumber']);
            if ($foundTracking !== '') {
                $trackingNumber = $foundTracking;
            }

            $rowStatus = $this->pickField($row, ['SonDurum', 'Durumu', 'Durum', 'KargoDurumu', 'Status', 'Statu']);
            if ($rowStatus !== '') {
                $statusDescription = $rowStatus;
            }

            $rawDate = $this->pickField($row, ['HareketTarihi', 'Tarih', 'IslemTarihi', 'TarihSaat', 'Date']);
            $description = $this->pickField($row, ['Aciklama', 'Hareket', 'Islem', 'Durumu', 'Durum', 'Description']);
            $location = $this->pickField($row, ['SubeAdi', 'Birim', 'Sube', 'Konum', 'Location', 'Il']);

            if ($rawDate !== '' || $description !== '' || $location !== '') {
                $parsedDate = $rawDate !== '' ? TurkishNormalizer::parseDate($rawDate) : '';
                $timestamp = $parsedDate !== '' ? $parsedDate : $rawDate;
                $events[] = new TrackingEventDto(
                    timestamp: $timestamp,
                    description: $description !== '' ? $description : $rowStatus,
                    location: $location,
                    rawStatus: $rowStatus !== '' ? $rowStatus : $description,
                );
            }
        }

        if ($statusDescription === '' && $events !== []) {
            $lastEvent = $events[count($events) - 1];
            $statusDescription = $lastEvent->description !== '' ? $lastEvent->description : $lastEvent->rawStatus;
        }

        $status = $this->mapTurkishStatus($statusDescription);
        if ($status === ShipmentStatus::Unknown && $events !== []) {
            for ($i = count($events) - 1; $i >= 0; $i--) {
                $candidate = $this->mapTurkishStatus($events[$i]->rawStatus !== '' ? $events[$i]->rawStatus : $events[$i]->description);
                if ($candidate !== ShipmentStatus::Unknown) {
                    $status = $candidate;
                    break;
                }
            }
        }

        return [
            'tracking_number'    => $trackingNumber,
            'status'             => $status,
            'status_description' => $statusDescription,
            'events'             => $events,
        ];
    }

    /**
     * @param array<string, string> $row
     * @param list<string> $keys
     */
    private function pickField(array $row, array $keys): string
    {
        $lowerMap = [];
        foreach ($row as $k => $v) {
            $lowerMap[strtolower($k)] = $v;
        }

        foreach ($keys as $key) {
            $lk = strtolower($key);
            if (isset($lowerMap[$lk]) && trim($lowerMap[$lk]) !== '') {
                return trim($lowerMap[$lk]);
            }
        }

        return '';
    }

    private function mapTurkishStatus(string $statusText): ShipmentStatus
    {
        $folded = TurkishNormalizer::fold($statusText);
        if ($folded === '') {
            return ShipmentStatus::Unknown;
        }

        if (
            str_contains($folded, 'teslim edilemedi')
            || str_contains($folded, 'teslimat basarisiz')
            || str_contains($folded, 'ulasilamadi')
            || str_contains($folded, 'hasarli')
            || str_contains($folded, 'kayip')
        ) {
            return ShipmentStatus::Exception;
        }

        if (str_contains($folded, 'iade')) {
            return ShipmentStatus::Returned;
        }

        if (str_contains($folded, 'iptal')) {
            return ShipmentStatus::Cancelled;
        }

        if (
            str_contains($folded, 'teslim edildi')
            || str_contains($folded, 'aliciya teslim')
            || str_contains($folded, 'teslim alindi')
        ) {
            return ShipmentStatus::Delivered;
        }

        if (str_contains($folded, 'dagitim')) {
            return ShipmentStatus::OutForDelivery;
        }

        if (
            str_contains($folded, 'transfer')
            || str_contains($folded, 'aktarma')
            || str_contains($folded, 'yolda')
            || str_contains($folded, 'sube')
            || str_contains($folded, 'cikis')
            || str_contains($folded, 'varis')
        ) {
            return ShipmentStatus::InTransit;
        }

        if (
            str_contains($folded, 'alim')
            || str_contains($folded, 'kabul')
            || str_contains($folded, 'hazir')
            || str_contains($folded, 'olusturuldu')
            || str_contains($folded, 'barkod')
        ) {
            return ShipmentStatus::Created;
        }

        return ShipmentStatus::Unknown;
    }

    private function containsErrorKeyword(string $text): bool
    {
        $folded = TurkishNormalizer::fold($text);
        if ($folded === '') {
            return false;
        }

        $keywords = [
            'hata',
            'error',
            'yanlis',
            'eksik',
            'gecersiz',
            'bulunamadi',
            'yetki',
            'basarisiz',
            'iptal edilemez',
            'iptal edilemedi',
            'sifre',
        ];

        foreach ($keywords as $keyword) {
            if (str_contains($folded, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function isCredentialRejection(string $text): bool
    {
        $folded = TurkishNormalizer::fold($text);
        if ($folded === '') {
            return false;
        }

        $keywords = [
            'hatali',
            'gecersiz sifre',
            'gecersiz kullanici',
            'yetki',
            'kullanici adi veya sifre',
            'sifre yanlis',
            'dogrulanamadi',
            'unauthorized',
            'authentication',
        ];

        foreach ($keywords as $keyword) {
            if (str_contains($folded, $keyword)) {
                return true;
            }
        }

        return false;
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

    private function resolveCreateMethod(): string
    {
        $configured = trim((string) ($this->config['api_method'] ?? self::METHOD_CREATE_DEFAULT));
        if (strcasecmp($configured, self::METHOD_CREATE_ORTAK_BARKOD) === 0) {
            return self::METHOD_CREATE_ORTAK_BARKOD;
        }

        return self::METHOD_CREATE_DEFAULT;
    }

    private function getEndpoint(): string
    {
        $custom = trim((string) ($this->config['custom_base_url'] ?? ''));
        if ($custom !== '') {
            $trimmed = rtrim($custom, '/');
            if (!str_ends_with(strtolower($trimmed), '.asmx')) {
                return $trimmed . '/services.asmx';
            }

            return $trimmed;
        }

        if ($this->getEnvironment() === 'sandbox') {
            return self::SANDBOX_ENDPOINT;
        }

        return self::PRODUCTION_ENDPOINT;
    }

    private function getEnvironment(): string
    {
        $env = strtolower(trim((string) ($this->config['environment'] ?? 'production')));

        return $env === 'sandbox' ? 'sandbox' : 'production';
    }

    private function getUsername(): string
    {
        return trim((string) ($this->config['username'] ?? ''));
    }

    private function getPassword(): string
    {
        return trim((string) ($this->config['password'] ?? ''));
    }

    private function getCustomerCode(): string
    {
        $customerCode = trim((string) ($this->config['customer_code'] ?? ''));

        return $customerCode !== '' ? $customerCode : $this->getUsername();
    }

    private function getIntConfig(string $key, int $default): int
    {
        if (!isset($this->config[$key]) || $this->config[$key] === '') {
            return $default;
        }

        $value = (int) $this->config[$key];

        return $value > 0 ? $value : $default;
    }
}
