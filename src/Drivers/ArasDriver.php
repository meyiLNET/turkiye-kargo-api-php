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

final class ArasDriver implements CarrierDriverInterface
{
    private const CARRIER_CODE = 'aras';
    private const SOAP_NS = 'http://tempuri.org/';

    private const ORDER_SANDBOX_URL = 'https://customerservicestest.araskargo.com.tr/arascargoservice/arascargoservice.asmx';
    private const ORDER_PRODUCTION_URL = 'https://customerws.araskargo.com.tr/arascargoservice/arascargoservice.asmx';
    private const ORDER_SERVICE_PATH = '/arascargoservice/arascargoservice.asmx';

    private const QUERY_SANDBOX_URL = 'https://customerservicestest.araskargo.com.tr/ArasCargoCustomerIntegrationService/ArasCargoIntegrationService.svc';
    private const QUERY_PRODUCTION_URL = 'https://customerservices.araskargo.com.tr/ArasCargoCustomerIntegrationService/ArasCargoIntegrationService.svc';
    private const QUERY_SERVICE_PATH = '/ArasCargoCustomerIntegrationService/ArasCargoIntegrationService.svc';
    private const QUERY_SOAP_ACTION = 'http://tempuri.org/IArasCargoIntegrationService/GetQueryJSON';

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
        return 'Aras Kargo';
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

        return 'https://kargotakip.araskargo.com.tr/mainpage.aspx?code=' . rawurlencode($trimmed);
    }

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array
    {
        $errors = [];

        if ($this->getUsername() === '') {
            $errors[] = 'Aras Kargo kullanıcı adı (username) zorunludur.';
        }

        if ($this->getPassword() === '') {
            $errors[] = 'Aras Kargo şifresi (password) zorunludur.';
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

        try {
            $response = $this->callQueryJson('CONN-TEST-0');
            $resultJson = SoapHelper::findFirstText($response['simpleXml'], 'GetQueryJSONResult');

            if ($resultJson !== null && $resultJson !== '' && $this->looksLikeAuthError($resultJson)) {
                return [
                    'ok'      => false,
                    'message' => 'Aras Kargo kimlik doğrulaması başarısız: ' . $resultJson,
                    'details' => [
                        'http_status'    => $response['status'],
                        'query_endpoint' => $this->getQueryEndpoint(),
                    ],
                ];
            }

            return [
                'ok'      => true,
                'message' => 'Aras Kargo bağlantısı başarıyla doğrulandı.',
                'details' => [
                    'http_status'    => $response['status'],
                    'order_endpoint' => $this->getOrderEndpoint(),
                    'query_endpoint' => $this->getQueryEndpoint(),
                ],
            ];
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Aras Kargo bağlantı testi başarısız: ' . $e->getMessage(),
                'details' => [
                    'order_endpoint' => $this->getOrderEndpoint(),
                    'query_endpoint' => $this->getQueryEndpoint(),
                ],
            ];
        }
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->assertValidConfig();

        $username = $this->getUsername();
        $password = $this->getPassword();
        $pieceCount = max(1, $request->parcel->pieceCount);
        $weight = max(0.1, $request->parcel->weightKg);
        $volumetricWeight = $request->parcel->desi > 0.0 ? $request->parcel->desi : $weight;
        $volumetricWeight = max(0.1, $volumetricWeight);

        $description = trim($request->note !== '' ? $request->note : $request->parcel->content);
        $receiverPhone = TurkishNormalizer::normalizePhone($request->receiver->phone);
        $payorTypeCode = $this->resolvePayorTypeCode($request->paymentType);
        $isCod = $request->codAmount > 0.0 ? '1' : '0';
        $codAmount = $request->codAmount > 0.0 ? number_format($request->codAmount, 2, '.', '') : '0';

        $pieceWeight = max(0.1, round($weight / $pieceCount, 2));
        $pieceVolumetric = max(0.1, round($volumetricWeight / $pieceCount, 2));
        $pieceDetailsXml = '';
        for ($i = 1; $i <= $pieceCount; $i++) {
            $barcode = "{$request->referenceId}_{$i}";
            $pieceDetailsXml .= '<tem:PieceDetail>'
                . '<tem:VolumetricWeight>' . $this->formatDecimal($pieceVolumetric) . '</tem:VolumetricWeight>'
                . '<tem:Weight>' . $this->formatDecimal($pieceWeight) . '</tem:Weight>'
                . '<tem:BarcodeNumber>' . SoapHelper::escapeXml($barcode) . '</tem:BarcodeNumber>'
                . '<tem:Description>' . SoapHelper::escapeXml($description) . '</tem:Description>'
                . '</tem:PieceDetail>';
        }

        $bodyXml = '<tem:SetOrder xmlns:tem="' . self::SOAP_NS . '">'
            . '<tem:orderInfo>'
            . '<tem:Order>'
            . '<tem:UserName>' . SoapHelper::escapeXml($username) . '</tem:UserName>'
            . '<tem:Password>' . SoapHelper::escapeXml($password) . '</tem:Password>'
            . '<tem:TradingWaybillNumber>' . SoapHelper::escapeXml($request->orderNumber) . '</tem:TradingWaybillNumber>'
            . '<tem:InvoiceNumber>' . SoapHelper::escapeXml($request->orderNumber) . '</tem:InvoiceNumber>'
            . '<tem:IntegrationCode>' . SoapHelper::escapeXml($request->referenceId) . '</tem:IntegrationCode>'
            . '<tem:ReceiverName>' . SoapHelper::escapeXml($request->receiver->fullName) . '</tem:ReceiverName>'
            . '<tem:ReceiverAddress>' . SoapHelper::escapeXml($request->receiver->addressLine) . '</tem:ReceiverAddress>'
            . '<tem:ReceiverPhone1>' . SoapHelper::escapeXml($receiverPhone) . '</tem:ReceiverPhone1>'
            . '<tem:ReceiverCityName>' . SoapHelper::escapeXml($request->receiver->city) . '</tem:ReceiverCityName>'
            . '<tem:ReceiverTownName>' . SoapHelper::escapeXml($request->receiver->district) . '</tem:ReceiverTownName>'
            . '<tem:VolumetricWeight>' . $this->formatDecimal($volumetricWeight) . '</tem:VolumetricWeight>'
            . '<tem:Weight>' . $this->formatDecimal($weight) . '</tem:Weight>'
            . '<tem:PieceCount>' . $pieceCount . '</tem:PieceCount>'
            . '<tem:Description>' . SoapHelper::escapeXml($description) . '</tem:Description>'
            . '<tem:PayorTypeCode>' . SoapHelper::escapeXml($payorTypeCode) . '</tem:PayorTypeCode>'
            . '<tem:IsCod>' . $isCod . '</tem:IsCod>'
            . '<tem:CodAmount>' . $codAmount . '</tem:CodAmount>'
            . '<tem:CodCollectionType>0</tem:CodCollectionType>'
            . '<tem:CodBillingType>0</tem:CodBillingType>'
            . '<tem:PieceDetails>' . $pieceDetailsXml . '</tem:PieceDetails>'
            . '</tem:Order>'
            . '</tem:orderInfo>'
            . '<tem:userName>' . SoapHelper::escapeXml($username) . '</tem:userName>'
            . '<tem:password>' . SoapHelper::escapeXml($password) . '</tem:password>'
            . '</tem:SetOrder>';

        $response = $this->callOrderService('SetOrder', $bodyXml);
        $xml = $response['simpleXml'];

        $orderInfoNodes = SoapHelper::findAllByLocalName($xml, 'OrderResultInfo');
        $contextNode = $orderInfoNodes[0] ?? $xml;

        $resultCode = SoapHelper::findFirstText($contextNode, 'ResultCode');
        $resultMessage = SoapHelper::findFirstText($contextNode, 'ResultMessage');

        if ($resultCode !== null && $resultCode !== '' && $resultCode !== '0') {
            $message = ($resultMessage !== null && $resultMessage !== '')
                ? $resultMessage
                : "Aras Kargo gönderi oluşturma hatası (Kod: {$resultCode}).";

            throw new CarrierException(
                $message,
                self::CARRIER_CODE,
                $response['status'],
                HttpClient::redactPayload($response['xml']),
            );
        }

        $invoiceKey = trim((string) (SoapHelper::findFirstText($contextNode, 'InvoiceKey') ?? ''));
        $shipmentId = $invoiceKey !== '' ? $invoiceKey : $request->referenceId;
        $realTracking = ($invoiceKey !== '' && $invoiceKey !== $request->referenceId && $invoiceKey !== $request->orderNumber)
            ? $invoiceKey
            : '';

        return new ShipmentResult(
            carrierShipmentId: $shipmentId,
            referenceId: $request->referenceId,
            trackingNumber: $realTracking,
            barcodeValue: $request->referenceId,
            trackingUrl: $realTracking !== '' ? $this->getPublicTrackingUrl($realTracking) : null,
            label: null,
            rawResponse: $response['xml'],
        );
    }

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult
    {
        $this->assertValidConfig();

        $integrationCode = trim($referenceId) !== '' ? trim($referenceId) : trim((string) $carrierShipmentId);
        if ($integrationCode === '') {
            return null;
        }

        $bodyXml = '<tem:GetBarcode xmlns:tem="' . self::SOAP_NS . '">'
            . '<tem:userName>' . SoapHelper::escapeXml($this->getUsername()) . '</tem:userName>'
            . '<tem:password>' . SoapHelper::escapeXml($this->getPassword()) . '</tem:password>'
            . '<tem:integrationCode>' . SoapHelper::escapeXml($integrationCode) . '</tem:integrationCode>'
            . '</tem:GetBarcode>';

        $response = $this->callOrderService('GetBarcode', $bodyXml);
        $xml = $response['simpleXml'];

        $zplChunks = $this->extractNodeTextValues($xml, 'ZebraZpl');
        if ($zplChunks !== []) {
            return new LabelResult(
                format: 'zpl',
                content: implode("\n", $zplChunks),
                barcodeValue: $integrationCode,
                fileExtension: 'zpl',
            );
        }

        $imageChunks = $this->extractNodeTextValues($xml, 'Images');
        if ($imageChunks !== []) {
            return new LabelResult(
                format: 'png',
                content: $imageChunks[0],
                barcodeValue: $integrationCode,
                fileExtension: 'png',
            );
        }

        return null;
    }

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $this->assertValidConfig();

        $integrationCode = ($referenceId !== null && trim($referenceId) !== '')
            ? trim($referenceId)
            : trim($trackingNumber);

        $response = $this->callQueryJson($integrationCode);
        $jsonText = SoapHelper::findFirstText($response['simpleXml'], 'GetQueryJSONResult');

        if ($jsonText === null || $jsonText === '') {
            return new TrackingResult(
                trackingNumber: '',
                status: ShipmentStatus::Unknown,
                statusDescription: 'Kargo hareket bilgisi bulunamadı.',
                events: [],
                trackingUrl: null,
                rawResponse: $response['xml'],
            );
        }

        $decoded = json_decode($jsonText, true);
        if (!is_array($decoded)) {
            if ($this->looksLikeAuthError($jsonText)) {
                throw new CarrierException(
                    'Aras Kargo sorgu kimlik doğrulaması başarısız: ' . $jsonText,
                    self::CARRIER_CODE,
                    $response['status'],
                    HttpClient::redactPayload($response['xml']),
                );
            }

            return new TrackingResult(
                trackingNumber: $trackingNumber,
                status: ShipmentStatus::Unknown,
                statusDescription: $jsonText,
                events: [],
                trackingUrl: $this->getPublicTrackingUrl($trackingNumber),
                rawResponse: $jsonText,
            );
        }

        $rows = $this->extractCargoRows($decoded);
        if ($rows === []) {
            return new TrackingResult(
                trackingNumber: '',
                status: ShipmentStatus::Unknown,
                statusDescription: 'Kargo kaydı bulunamadı.',
                events: [],
                trackingUrl: null,
                rawResponse: $decoded,
            );
        }

        $latestRow = $rows[array_key_last($rows)];
        $resolvedTracking = trim((string) ($this->firstNonEmptyField($latestRow, ['KARGO_TAKIP_NO']) ?? ''));
        $durumKodu = $this->firstNonEmptyField($latestRow, ['DURUM_KODU']) ?? '';
        $durumu = $this->firstNonEmptyField($latestRow, ['DURUMU']) ?? '';
        $status = $this->mapStatus($durumKodu, $durumu);
        $statusDescription = $durumu !== '' ? $durumu : $status->labelTr();

        $events = $this->buildTrackingEvents($rows);

        return new TrackingResult(
            trackingNumber: $resolvedTracking,
            status: $status,
            statusDescription: $statusDescription,
            events: $events,
            trackingUrl: $resolvedTracking !== '' ? $this->getPublicTrackingUrl($resolvedTracking) : null,
            rawResponse: $decoded,
        );
    }

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $this->assertValidConfig();

        $integrationCode = ($referenceId !== null && trim($referenceId) !== '')
            ? trim($referenceId)
            : trim($trackingNumber);

        try {
            $cancelBody = '<tem:CancelDispatch xmlns:tem="' . self::SOAP_NS . '">'
                . '<tem:userName>' . SoapHelper::escapeXml($this->getUsername()) . '</tem:userName>'
                . '<tem:password>' . SoapHelper::escapeXml($this->getPassword()) . '</tem:password>'
                . '<tem:integrationCode>' . SoapHelper::escapeXml($integrationCode) . '</tem:integrationCode>'
                . '</tem:CancelDispatch>';

            $response = $this->callOrderService('CancelDispatch', $cancelBody);
            $xml = $response['simpleXml'];

            $resultCode = SoapHelper::findFirstText($xml, 'ResultCode');
            $resultMessage = SoapHelper::findFirstText($xml, 'ResultMessage') ?? '';
            $cancelled = $resultCode === '0'
                || strtolower((string) $resultCode) === 'true'
                || ($resultCode === null && $resultMessage === '');

            return new CancelResult(
                trackingNumber: $trackingNumber,
                cancelled: $cancelled,
                message: $resultMessage !== '' ? $resultMessage : ($cancelled ? 'Gönderi iptal edildi.' : 'Gönderi iptal edilemedi.'),
                rawResponse: $response['xml'],
            );
        } catch (CarrierException) {
            return $this->cancelWithSetCanceledShipment($trackingNumber, $integrationCode);
        }
    }

    private function cancelWithSetCanceledShipment(string $trackingNumber, string $cargoKey): CancelResult
    {
        $bodyXml = '<tem:SetCanceledShipment xmlns:tem="' . self::SOAP_NS . '">'
            . '<tem:userName>' . SoapHelper::escapeXml($this->getUsername()) . '</tem:userName>'
            . '<tem:password>' . SoapHelper::escapeXml($this->getPassword()) . '</tem:password>'
            . '<tem:language>TR</tem:language>'
            . '<tem:cargoKey>'
            . '<tem:string>' . SoapHelper::escapeXml($cargoKey) . '</tem:string>'
            . '</tem:cargoKey>'
            . '</tem:SetCanceledShipment>';

        $response = $this->callOrderService('SetCanceledShipment', $bodyXml);
        $xml = $response['simpleXml'];

        $infoNodes = SoapHelper::findAllByLocalName($xml, 'CanceledShipmentInfo');
        $contextNode = $infoNodes[0] ?? $xml;

        $successFlag = strtolower((string) (SoapHelper::findFirstText($contextNode, 'SuccessFlag') ?? ''));
        $operationMessage = SoapHelper::findFirstText($contextNode, 'OperationMessage') ?? '';
        $cancelled = in_array($successFlag, ['true', '1'], true);

        return new CancelResult(
            trackingNumber: $trackingNumber,
            cancelled: $cancelled,
            message: $operationMessage !== '' ? $operationMessage : ($cancelled ? 'Gönderi iptal edildi.' : 'Gönderi iptal edilemedi.'),
            rawResponse: $response['xml'],
        );
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function callOrderService(string $operation, string $bodyXml): array
    {
        return SoapHelper::call(
            $this->http,
            $this->getOrderEndpoint(),
            self::SOAP_NS . $operation,
            $bodyXml,
            self::CARRIER_CODE,
        );
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function callQueryJson(string $integrationCode): array
    {
        $loginXml = '<LoginInfo>'
            . '<UserName>' . SoapHelper::escapeXml($this->getQueryUsername()) . '</UserName>'
            . '<Password>' . SoapHelper::escapeXml($this->getQueryPassword()) . '</Password>'
            . '<CustomerCode>' . SoapHelper::escapeXml($this->getCustomerCode()) . '</CustomerCode>'
            . '</LoginInfo>';

        $queryXml = '<QueryInfo>'
            . '<QueryType>1</QueryType>'
            . '<IntegrationCode>' . SoapHelper::escapeXml($integrationCode) . '</IntegrationCode>'
            . '</QueryInfo>';

        $bodyXml = '<tem:GetQueryJSON xmlns:tem="' . self::SOAP_NS . '">'
            . '<tem:loginInfo>' . SoapHelper::escapeXml($loginXml) . '</tem:loginInfo>'
            . '<tem:queryInfo>' . SoapHelper::escapeXml($queryXml) . '</tem:queryInfo>'
            . '</tem:GetQueryJSON>';

        return SoapHelper::call(
            $this->http,
            $this->getQueryEndpoint(),
            self::QUERY_SOAP_ACTION,
            $bodyXml,
            self::CARRIER_CODE,
        );
    }

    private function getOrderEndpoint(): string
    {
        $custom = trim((string) ($this->config['custom_base_url'] ?? ''));
        if ($custom !== '') {
            $trimmed = rtrim($custom, '/');
            if (str_ends_with(strtolower($trimmed), '.asmx')) {
                return $trimmed;
            }

            return $trimmed . self::ORDER_SERVICE_PATH;
        }

        return $this->isProduction() ? self::ORDER_PRODUCTION_URL : self::ORDER_SANDBOX_URL;
    }

    private function getQueryEndpoint(): string
    {
        $custom = trim((string) ($this->config['query_custom_base_url'] ?? ''));
        if ($custom !== '') {
            $trimmed = rtrim($custom, '/');
            if (str_ends_with(strtolower($trimmed), '.svc')) {
                return $trimmed;
            }

            return $trimmed . self::QUERY_SERVICE_PATH;
        }

        return $this->isProduction() ? self::QUERY_PRODUCTION_URL : self::QUERY_SANDBOX_URL;
    }

    private function isProduction(): bool
    {
        $env = strtolower(trim((string) ($this->config['environment'] ?? 'sandbox')));

        return $env === 'production' || $env === 'prod';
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
        return trim((string) ($this->config['customer_code'] ?? ''));
    }

    private function getQueryUsername(): string
    {
        $queryUser = trim((string) ($this->config['query_username'] ?? ''));

        return $queryUser !== '' ? $queryUser : $this->getUsername();
    }

    private function getQueryPassword(): string
    {
        $queryPass = trim((string) ($this->config['query_password'] ?? ''));

        return $queryPass !== '' ? $queryPass : $this->getPassword();
    }

    private function resolvePayorTypeCode(string $paymentType): string
    {
        if (strtolower(trim($paymentType)) === 'receiver') {
            return '2';
        }

        $configured = trim((string) ($this->config['payor_type_code'] ?? ''));
        if ($configured === '1' || $configured === '2') {
            return $configured;
        }

        return '1';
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

    private function formatDecimal(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }

    /**
     * Extract non-empty text entries from wrapper nodes (supports both direct text and child list items).
     *
     * @return list<string>
     */
    private function extractNodeTextValues(SimpleXMLElement $root, string $localName): array
    {
        $nodes = SoapHelper::findAllByLocalName($root, $localName);
        $values = [];

        foreach ($nodes as $node) {
            $children = $node->xpath('./*');
            if (is_array($children) && $children !== []) {
                foreach ($children as $child) {
                    if ($child instanceof SimpleXMLElement) {
                        $text = trim((string) $child);
                        if ($text !== '') {
                            $values[] = $text;
                        }
                    }
                }
                continue;
            }

            $text = trim((string) $node);
            if ($text !== '') {
                $values[] = $text;
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return list<array<string, mixed>>
     */
    private function extractCargoRows(array $decoded): array
    {
        $queryResult = $decoded['QueryResult'] ?? $decoded;
        if (!is_array($queryResult)) {
            return [];
        }

        $cargo = $queryResult['Cargo'] ?? null;
        if (!is_array($cargo) || $cargo === []) {
            return [];
        }

        if (array_is_list($cargo)) {
            $rows = [];
            foreach ($cargo as $item) {
                if (is_array($item)) {
                    $rows[] = $item;
                }
            }

            return $rows;
        }

        return [$cargo];
    }

    private function mapStatus(string $durumKodu, string $durumu): ShipmentStatus
    {
        $mapped = match (trim($durumKodu)) {
            '1' => ShipmentStatus::Created,
            '2', '3', '5' => ShipmentStatus::InTransit,
            '4' => ShipmentStatus::OutForDelivery,
            '6' => ShipmentStatus::Delivered,
            '7' => ShipmentStatus::Returned,
            '8' => ShipmentStatus::Cancelled,
            default => null,
        };

        if ($mapped !== null) {
            return $mapped;
        }

        $folded = TurkishNormalizer::fold($durumu);
        if ($folded === '') {
            return ShipmentStatus::Unknown;
        }

        if (str_contains($folded, 'teslim edildi') || str_contains($folded, 'teslimat yapildi')) {
            return ShipmentStatus::Delivered;
        }
        if (str_contains($folded, 'dagitim') || str_contains($folded, 'kurye')) {
            return ShipmentStatus::OutForDelivery;
        }
        if (str_contains($folded, 'iade')) {
            return ShipmentStatus::Returned;
        }
        if (str_contains($folded, 'iptal')) {
            return ShipmentStatus::Cancelled;
        }
        if (str_contains($folded, 'yolda') || str_contains($folded, 'transfer') || str_contains($folded, 'sube') || str_contains($folded, 'aktarma')) {
            return ShipmentStatus::InTransit;
        }
        if (str_contains($folded, 'cikis') || str_contains($folded, 'kabul') || str_contains($folded, 'hazir') || str_contains($folded, 'kayit')) {
            return ShipmentStatus::Created;
        }

        return ShipmentStatus::fromString($durumu);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<TrackingEventDto>
     */
    private function buildTrackingEvents(array $rows): array
    {
        $events = [];
        $seen = [];

        foreach ($rows as $row) {
            $cikisSube = $this->firstNonEmptyField($row, ['CIKIS_SUBE']) ?? '';
            $varisSube = $this->firstNonEmptyField($row, ['VARIS_SUBE']) ?? '';
            $aciklama = $this->firstNonEmptyField($row, ['ACIKLAMA']) ?? '';
            $durumu = $this->firstNonEmptyField($row, ['DURUMU']) ?? '';
            $durumKodu = $this->firstNonEmptyField($row, ['DURUM_KODU']) ?? '';

            $cikisTarihi = $this->firstNonEmptyField($row, ['CIKIS_TARIHI']);
            if ($cikisTarihi !== null) {
                $ts = TurkishNormalizer::parseDate($cikisTarihi) ?: $cikisTarihi;
                $desc = 'Kargo çıkışı yapıldı';
                $this->appendUniqueEvent($events, $seen, $ts, $desc, $cikisSube, $durumKodu);
            }

            $islemTarihi = $this->firstNonEmptyField($row, ['ISLEM_TARIHI']);
            if ($islemTarihi !== null) {
                $ts = TurkishNormalizer::parseDate($islemTarihi) ?: $islemTarihi;
                $desc = $aciklama !== '' ? $aciklama : ($durumu !== '' ? $durumu : 'Kargo hareketi');
                $location = $varisSube !== '' ? $varisSube : $cikisSube;
                $this->appendUniqueEvent($events, $seen, $ts, $desc, $location, $durumKodu);
            }

            $teslimTarihi = $this->firstNonEmptyField($row, ['TESLIM_TARIHI']);
            if ($teslimTarihi !== null) {
                $ts = TurkishNormalizer::parseDate($teslimTarihi) ?: $teslimTarihi;
                $desc = $aciklama !== '' ? $aciklama : 'Teslim edildi';
                $location = $varisSube !== '' ? $varisSube : $cikisSube;
                $this->appendUniqueEvent($events, $seen, $ts, $desc, $location, $durumKodu !== '' ? $durumKodu : '6');
            }

            if ($cikisTarihi === null && $islemTarihi === null && $teslimTarihi === null && ($aciklama !== '' || $durumu !== '')) {
                $desc = $aciklama !== '' ? $aciklama : $durumu;
                $location = $varisSube !== '' ? $varisSube : $cikisSube;
                $this->appendUniqueEvent($events, $seen, '', $desc, $location, $durumKodu);
            }
        }

        return $events;
    }

    /**
     * @param list<TrackingEventDto> $events
     * @param array<string, bool> $seen
     */
    private function appendUniqueEvent(
        array &$events,
        array &$seen,
        string $timestamp,
        string $description,
        string $location,
        string $rawStatus,
    ): void {
        $key = $timestamp . '|' . $description . '|' . $location;
        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;
        $events[] = new TrackingEventDto(
            timestamp: $timestamp,
            description: $description,
            location: $location,
            rawStatus: $rawStatus,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $keys
     */
    private function firstNonEmptyField(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $row) || $row[$key] === null) {
                continue;
            }
            $value = trim((string) $row[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function looksLikeAuthError(string $text): bool
    {
        $folded = TurkishNormalizer::fold($text);
        $needles = [
            'yetki',
            'kullanici',
            'sifre',
            'hatali giris',
            'authentication',
            'unauthorized',
            'invalid user',
            'login failed',
            'password',
        ];

        foreach ($needles as $needle) {
            if (str_contains($folded, $needle)) {
                return true;
            }
        }

        return false;
    }
}
