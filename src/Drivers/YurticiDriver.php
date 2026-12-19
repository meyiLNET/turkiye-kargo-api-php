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

final class YurticiDriver implements CarrierDriverInterface
{
    private const SERVICE_PATH = '/KOPSWebServices/ShippingOrderDispatcherServices';
    private const SANDBOX_BASE_URL = 'http://testwebservices.yurticikargo.com:9090';
    private const PRODUCTION_BASE_URL = 'https://ws.yurticikargo.com';
    private const SOAP_NS = 'http://yurticikargo.com.tr/ShippingOrderDispatcherServices';
    private const SOAP_ACTION = '';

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
        return 'yurtici';
    }

    public function getDisplayName(): string
    {
        return 'Yurtiçi Kargo';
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
        $trimmed = trim($trackingNumber);
        if ($trimmed === '') {
            return null;
        }

        return 'https://www.yurticikargo.com/tr/online-servisler/gonderi-sorgula?code=' . rawurlencode($trimmed);
    }

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array
    {
        $errors = [];

        if ($this->getUsername() === '') {
            $errors[] = 'Yurtiçi Kargo web servis kullanıcı adı (ws_user_name) gereklidir.';
        }

        if ($this->getPassword() === '') {
            $errors[] = 'Yurtiçi Kargo web servis şifresi (ws_password) gereklidir.';
        }

        return [
            'valid'  => $errors === [],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{ok: bool, message: string, http_status: ?int, details: array<string, mixed>}
     */
    public function testConnection(): array
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            return [
                'ok'          => false,
                'message'     => implode(' ', $validation['errors']),
                'http_status' => null,
                'details'     => ['errors' => $validation['errors']],
            ];
        }

        try {
            $res = $this->executeQueryShipment('CONN-TEST-0');
        } catch (CarrierException $e) {
            return [
                'ok'          => false,
                'message'     => $e->getMessage(),
                'http_status' => $e->getHttpStatus(),
                'details'     => [
                    'http_status' => $e->getHttpStatus(),
                    'endpoint'    => $this->resolveEndpoint(),
                ],
            ];
        }

        $xml = $res['simpleXml'];
        $errCode = SoapHelper::findFirstText($xml, 'errCode') ?? '';
        $errMessage = SoapHelper::findFirstText($xml, 'errMessage') ?? '';
        $outResult = SoapHelper::findFirstText($xml, 'outResult') ?? '';

        if ($this->isAuthError($errCode, $errMessage, $outResult)) {
            $detailMsg = $errMessage !== '' ? $errMessage : ($outResult !== '' ? $outResult : 'Yetkilendirme başarısız.');

            return [
                'ok'          => false,
                'message'     => 'Yurtiçi Kargo kimlik doğrulama hatası: ' . $detailMsg,
                'http_status' => $res['status'],
                'details'     => [
                    'http_status' => $res['status'],
                    'err_code'    => $errCode,
                    'endpoint'    => $this->resolveEndpoint(),
                ],
            ];
        }

        if ($res['status'] >= 500 || $res['status'] === 0) {
            return [
                'ok'          => false,
                'message'     => 'Yurtiçi Kargo servisi beklenmeyen HTTP kodu döndürdü: ' . $res['status'],
                'http_status' => $res['status'],
                'details'     => [
                    'http_status' => $res['status'],
                    'endpoint'    => $this->resolveEndpoint(),
                ],
            ];
        }

        return [
            'ok'          => true,
            'message'     => 'Yurtiçi Kargo SOAP bağlantısı başarılı.',
            'http_status' => $res['status'],
            'details'     => [
                'http_status' => $res['status'],
                'endpoint'    => $this->resolveEndpoint(),
            ],
        ];
    }

    public function createShipment(ShipmentRequest $request): ShipmentResult
    {
        $this->assertValidConfig();

        $cargoKey = trim($request->referenceId) !== ''
            ? trim($request->referenceId)
            : trim($request->orderNumber);

        $invoiceKey = $cargoKey;
        $receiverPhone = TurkishNormalizer::normalizePhone($request->receiver->phone);
        $kg = max(0.1, $request->parcel->weightKg);
        $desi = $request->parcel->desi > 0.0 ? $request->parcel->desi : $kg;
        $cargoCount = max(1, $request->parcel->pieceCount);
        $description = trim($request->note !== '' ? $request->note : $request->parcel->content);
        $taxNumber = trim($request->receiver->taxNumber);

        $taxNumberXml = $taxNumber !== ''
            ? '<taxNumber>' . SoapHelper::escapeXml($taxNumber) . '</taxNumber>'
            : '';

        $codXml = '';
        if ($request->paymentType === 'cod' && $request->codAmount > 0.0) {
            $codXml = '<ttCollectionType>0</ttCollectionType>'
                . '<ttInvoiceAmount>' . number_format($request->codAmount, 2, '.', '') . '</ttInvoiceAmount>'
                . '<ttDocumentId>' . $this->getIntConfig('tt_document_id', 0) . '</ttDocumentId>'
                . '<dcSelectedCredit>' . $this->getIntConfig('dc_selected_credit', 0) . '</dcSelectedCredit>'
                . '<dcCreditRule>' . $this->getIntConfig('dc_credit_rule', 0) . '</dcCreditRule>';
        }

        $bodyXml = '<tns:createShipment xmlns:tns="' . self::SOAP_NS . '">'
            . '<wsUserName>' . SoapHelper::escapeXml($this->getUsername()) . '</wsUserName>'
            . '<wsPassword>' . SoapHelper::escapeXml($this->getPassword()) . '</wsPassword>'
            . '<userLanguage>' . SoapHelper::escapeXml($this->getUserLanguage()) . '</userLanguage>'
            . '<ShippingOrderVO>'
            . '<cargoKey>' . SoapHelper::escapeXml($cargoKey) . '</cargoKey>'
            . '<invoiceKey>' . SoapHelper::escapeXml($invoiceKey) . '</invoiceKey>'
            . '<receiverCustName>' . SoapHelper::escapeXml(trim($request->receiver->fullName)) . '</receiverCustName>'
            . '<receiverAddress>' . SoapHelper::escapeXml(trim($request->receiver->addressLine)) . '</receiverAddress>'
            . '<cityName>' . SoapHelper::escapeXml(trim($request->receiver->city)) . '</cityName>'
            . '<townName>' . SoapHelper::escapeXml(trim($request->receiver->district)) . '</townName>'
            . '<receiverPhone1>' . SoapHelper::escapeXml($receiverPhone) . '</receiverPhone1>'
            . '<emailAddress>' . SoapHelper::escapeXml(trim($request->receiver->email)) . '</emailAddress>'
            . '<taxOfficeId>' . $this->getIntConfig('tax_office_id', 0) . '</taxOfficeId>'
            . $taxNumberXml
            . '<desi>' . number_format($desi, 2, '.', '') . '</desi>'
            . '<kg>' . number_format($kg, 2, '.', '') . '</kg>'
            . '<cargoCount>' . $cargoCount . '</cargoCount>'
            . '<description>' . SoapHelper::escapeXml($description) . '</description>'
            . $codXml
            . '</ShippingOrderVO>'
            . '</tns:createShipment>';

        $res = SoapHelper::call(
            $this->http,
            $this->resolveEndpoint(),
            self::SOAP_ACTION,
            $bodyXml,
            $this->getCode(),
        );

        $xml = $res['simpleXml'];
        $errCode = SoapHelper::findFirstText($xml, 'errCode');
        $outFlag = SoapHelper::findFirstText($xml, 'outFlag');

        if ($this->hasSoapBusinessError($errCode, $outFlag)) {
            $errMessage = SoapHelper::findFirstText($xml, 'errMessage');
            $outResult = SoapHelper::findFirstText($xml, 'outResult');
            $reason = $errMessage !== null && $errMessage !== ''
                ? $errMessage
                : ($outResult !== null && $outResult !== '' ? $outResult : ($errCode ?? 'Bilinmeyen hata'));

            throw new CarrierException(
                'Yurtiçi Kargo gönderi oluşturma hatası: ' . $reason,
                $this->getCode(),
                $res['status'],
                HttpClient::redactPayload($res['xml']),
                HttpClient::redactPayload($bodyXml),
            );
        }

        $returnedCargoKey = SoapHelper::findFirstText($xml, 'cargoKey');
        $resolvedCargoKey = ($returnedCargoKey !== null && $returnedCargoKey !== '')
            ? $returnedCargoKey
            : $cargoKey;

        return new ShipmentResult(
            carrierShipmentId: $resolvedCargoKey,
            referenceId: $request->referenceId,
            trackingNumber: '',
            barcodeValue: $resolvedCargoKey,
            trackingUrl: null,
            label: null,
            rawResponse: $res['xml'],
        );
    }

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult
    {
        return null;
    }

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult
    {
        $this->assertValidConfig();

        $key = trim($trackingNumber) !== '' ? trim($trackingNumber) : trim((string) $referenceId);
        if ($key === '') {
            throw new CarrierException('Takip numarası boş olamaz.', $this->getCode());
        }

        $res = $this->executeQueryShipment($key);
        $xml = $res['simpleXml'];

        $errCode = SoapHelper::findFirstText($xml, 'errCode');
        $outFlag = SoapHelper::findFirstText($xml, 'outFlag');
        $operationCode = SoapHelper::findFirstText($xml, 'operationCode');
        $operationStatus = SoapHelper::findFirstText($xml, 'operationStatus');
        $operationMessage = SoapHelper::findFirstText($xml, 'operationMessage');
        $docId = SoapHelper::findFirstText($xml, 'docId');
        $xmlTrackingUrl = SoapHelper::findFirstText($xml, 'trackingUrl');
        $cargoReasonExplanation = SoapHelper::findFirstText($xml, 'cargoReasonExplanation');
        $deliveryDate = SoapHelper::findFirstText($xml, 'deliveryDate');
        $deliveryTime = SoapHelper::findFirstText($xml, 'deliveryTime');

        if (
            $operationCode === null
            && $operationStatus === null
            && $this->hasSoapBusinessError($errCode, $outFlag)
        ) {
            $errMessage = SoapHelper::findFirstText($xml, 'errMessage');
            $outResult = SoapHelper::findFirstText($xml, 'outResult');
            $reason = $errMessage !== null && $errMessage !== ''
                ? $errMessage
                : ($outResult !== null && $outResult !== '' ? $outResult : ($errCode ?? 'Gönderi sorgulanamadı'));

            throw new CarrierException(
                'Yurtiçi Kargo takip hatası: ' . $reason,
                $this->getCode(),
                $res['status'],
                HttpClient::redactPayload($res['xml']),
            );
        }

        $status = $this->resolveTrackingStatus(
            $operationCode,
            $operationStatus,
            $operationMessage,
            $cargoReasonExplanation,
        );

        $events = $this->extractTrackingEvents($xml);
        if ($events === []) {
            $summaryDescription = $this->firstNonEmpty([
                $operationMessage,
                $cargoReasonExplanation,
                $operationStatus,
            ]);
            $summaryTimestamp = $this->parseDateAndTime($deliveryDate, $deliveryTime);

            if ($summaryDescription !== '' || $summaryTimestamp !== '') {
                $events[] = new TrackingEventDto(
                    timestamp: $summaryTimestamp,
                    description: $summaryDescription !== '' ? $summaryDescription : $status->labelTr(),
                    location: '',
                    rawStatus: $this->firstNonEmpty([$operationStatus, $operationCode]),
                );
            }
        }

        $statusDescription = $this->firstNonEmpty([
            $operationMessage,
            $cargoReasonExplanation,
            $operationStatus,
        ]);
        if ($statusDescription === '') {
            $statusDescription = $status->labelTr();
        }

        $realTrackingNo = ($docId !== null && trim($docId) !== '') ? trim($docId) : '';
        $resolvedTrackingUrl = ($xmlTrackingUrl !== null && $xmlTrackingUrl !== '')
            ? $xmlTrackingUrl
            : ($realTrackingNo !== '' ? $this->getPublicTrackingUrl($realTrackingNo) : null);

        return new TrackingResult(
            trackingNumber: $realTrackingNo,
            status: $status,
            statusDescription: $statusDescription,
            events: $events,
            trackingUrl: $resolvedTrackingUrl,
            rawResponse: $res['xml'],
        );
    }

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult
    {
        $this->assertValidConfig();

        $key = trim($trackingNumber) !== '' ? trim($trackingNumber) : trim((string) $referenceId);
        if ($key === '') {
            throw new CarrierException('İptal edilecek takip numarası boş olamaz.', $this->getCode());
        }

        $bodyXml = '<tns:cancelShipment xmlns:tns="' . self::SOAP_NS . '">'
            . '<wsUserName>' . SoapHelper::escapeXml($this->getUsername()) . '</wsUserName>'
            . '<wsPassword>' . SoapHelper::escapeXml($this->getPassword()) . '</wsPassword>'
            . '<userLanguage>' . SoapHelper::escapeXml($this->getUserLanguage()) . '</userLanguage>'
            . '<cargoKeys>' . SoapHelper::escapeXml($key) . '</cargoKeys>'
            . '</tns:cancelShipment>';

        $res = SoapHelper::call(
            $this->http,
            $this->resolveEndpoint(),
            self::SOAP_ACTION,
            $bodyXml,
            $this->getCode(),
        );

        $xml = $res['simpleXml'];
        $errCode = SoapHelper::findFirstText($xml, 'errCode');
        $outFlag = SoapHelper::findFirstText($xml, 'outFlag');
        $errMessage = SoapHelper::findFirstText($xml, 'errMessage');
        $outResult = SoapHelper::findFirstText($xml, 'outResult');

        $hasError = $this->hasSoapBusinessError($errCode, $outFlag);
        $cancelled = !$hasError;

        if ($cancelled) {
            $message = ($outResult !== null && $outResult !== '')
                ? $outResult
                : 'Gönderi iptal edildi.';
        } else {
            $message = $this->firstNonEmpty([
                $errMessage,
                $outResult,
                $errCode !== null && $errCode !== '' ? 'Hata kodu: ' . $errCode : null,
            ]);
            if ($message === '') {
                $message = 'Gönderi iptal edilemedi.';
            }
        }

        return new CancelResult(
            trackingNumber: $key,
            cancelled: $cancelled,
            message: $message,
            rawResponse: $res['xml'],
        );
    }

    /**
     * @return array{xml: string, dom: \DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    private function executeQueryShipment(string $key): array
    {
        $bodyXml = '<tns:queryShipment xmlns:tns="' . self::SOAP_NS . '">'
            . '<wsUserName>' . SoapHelper::escapeXml($this->getUsername()) . '</wsUserName>'
            . '<wsPassword>' . SoapHelper::escapeXml($this->getPassword()) . '</wsPassword>'
            . '<wsLanguage>' . SoapHelper::escapeXml($this->getUserLanguage()) . '</wsLanguage>'
            . '<keys>' . SoapHelper::escapeXml($key) . '</keys>'
            . '<keyType>0</keyType>'
            . '<addHistoricalData>true</addHistoricalData>'
            . '<onlyTracking>false</onlyTracking>'
            . '</tns:queryShipment>';

        return SoapHelper::call(
            $this->http,
            $this->resolveEndpoint(),
            self::SOAP_ACTION,
            $bodyXml,
            $this->getCode(),
        );
    }

    private function resolveEndpoint(): string
    {
        $custom = trim((string) ($this->config['custom_base_url'] ?? ''));
        if ($custom !== '') {
            $base = rtrim($custom, '/');
        } else {
            $env = strtolower(trim((string) ($this->config['environment'] ?? 'sandbox')));
            $base = in_array($env, ['production', 'prod', 'live'], true)
                ? self::PRODUCTION_BASE_URL
                : self::SANDBOX_BASE_URL;
        }

        if (stripos($base, self::SERVICE_PATH) === false) {
            $base .= self::SERVICE_PATH;
        }

        return $base;
    }

    private function getUsername(): string
    {
        $user = trim((string) ($this->config['ws_user_name'] ?? ''));
        if ($user === '') {
            $user = trim((string) ($this->config['ws_username'] ?? ''));
        }

        return $user;
    }

    private function getPassword(): string
    {
        return trim((string) ($this->config['ws_password'] ?? ''));
    }

    private function getUserLanguage(): string
    {
        $lang = trim((string) ($this->config['user_language'] ?? 'TR'));

        return $lang !== '' ? $lang : 'TR';
    }

    private function getIntConfig(string $key, int $default = 0): int
    {
        if (!isset($this->config[$key]) || $this->config[$key] === '') {
            return $default;
        }

        return (int) $this->config[$key];
    }

    private function assertValidConfig(): void
    {
        $validation = $this->validateConfig();
        if (!$validation['valid']) {
            throw new CarrierException(implode(' ', $validation['errors']), $this->getCode());
        }
    }

    private function hasSoapBusinessError(?string $errCode, ?string $outFlag): bool
    {
        if ($errCode !== null && $errCode !== '' && $errCode !== '0') {
            return true;
        }

        return $outFlag === '1' || $outFlag === '2';
    }

    private function isAuthError(string $errCode, string $errMessage, string $outResult): bool
    {
        if ($errCode === '999') {
            return true;
        }

        $haystack = TurkishNormalizer::fold($errMessage . ' ' . $outResult);
        if ($haystack === '') {
            return false;
        }

        foreach (['kullanici', 'sifre', 'yetki', 'unauthorized', 'authentication'] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function resolveTrackingStatus(
        ?string $operationCode,
        ?string $operationStatus,
        ?string $operationMessage,
        ?string $cargoReasonExplanation,
    ): ShipmentStatus {
        $textStatus = $this->mapOperationStatus($operationStatus);
        if ($textStatus === ShipmentStatus::Unknown && $operationMessage !== null) {
            $textStatus = $this->mapOperationStatus($operationMessage);
        }
        if ($textStatus === ShipmentStatus::Unknown && $cargoReasonExplanation !== null) {
            $textStatus = $this->mapOperationStatus($cargoReasonExplanation);
        }

        $code = trim((string) $operationCode);
        if ($code !== '') {
            $codeStatus = match ($code) {
                '0'      => ShipmentStatus::Created,
                '1', '2' => ShipmentStatus::InTransit,
                '3'      => ShipmentStatus::OutForDelivery,
                '4'      => $textStatus === ShipmentStatus::Returned
                    ? ShipmentStatus::Returned
                    : ShipmentStatus::Exception,
                '5'      => ShipmentStatus::Delivered,
                '6'      => ShipmentStatus::Cancelled,
                default  => ShipmentStatus::Unknown,
            };

            if ($codeStatus !== ShipmentStatus::Unknown) {
                return $codeStatus;
            }
        }

        return $textStatus;
    }

    private function mapOperationStatus(?string $status): ShipmentStatus
    {
        if ($status === null || trim($status) === '') {
            return ShipmentStatus::Unknown;
        }

        $folded = TurkishNormalizer::fold($status);

        if (str_contains($folded, 'teslim edilemedi')) {
            return ShipmentStatus::Exception;
        }
        if (str_contains($folded, 'iade')) {
            return ShipmentStatus::Returned;
        }
        if (str_contains($folded, 'teslim')) {
            return ShipmentStatus::Delivered;
        }
        if (str_contains($folded, 'iptal')) {
            return ShipmentStatus::Cancelled;
        }
        if (str_contains($folded, 'dagitim')) {
            return ShipmentStatus::OutForDelivery;
        }
        if (str_contains($folded, 'transfer') || str_contains($folded, 'sube') || str_contains($folded, 'yolda')) {
            return ShipmentStatus::InTransit;
        }
        if (str_contains($folded, 'nop') || str_contains($folded, 'hazir')) {
            return ShipmentStatus::Created;
        }

        return ShipmentStatus::Unknown;
    }

    /**
     * @return list<TrackingEventDto>
     */
    private function extractTrackingEvents(SimpleXMLElement $xml): array
    {
        $events = [];
        $nodeNames = ['invDocCargoVOArray', 'invDocCargoVO', 'cargoEventVO', 'shippingDeliveryItemDetailVO'];

        foreach ($nodeNames as $nodeName) {
            $nodes = SoapHelper::findAllByLocalName($xml, $nodeName);
            if ($nodes === []) {
                continue;
            }

            foreach ($nodes as $node) {
                $dateStr = $this->firstNonEmpty([
                    self::findNodeText($node, 'eventDate'),
                    self::findNodeText($node, 'operationDate'),
                    self::findNodeText($node, 'docDate'),
                    self::findNodeText($node, 'deliveryDate'),
                ]);
                $timeStr = $this->firstNonEmpty([
                    self::findNodeText($node, 'eventTime'),
                    self::findNodeText($node, 'operationTime'),
                    self::findNodeText($node, 'deliveryTime'),
                ]);
                $description = $this->firstNonEmpty([
                    self::findNodeText($node, 'eventName'),
                    self::findNodeText($node, 'operationMessage'),
                    self::findNodeText($node, 'cargoReasonExplanation'),
                    self::findNodeText($node, 'reasonName'),
                    self::findNodeText($node, 'description'),
                    self::findNodeText($node, 'operationStatus'),
                ]);
                $location = $this->firstNonEmpty([
                    self::findNodeText($node, 'unitName'),
                    self::findNodeText($node, 'branchName'),
                    self::findNodeText($node, 'cityName'),
                    self::findNodeText($node, 'townName'),
                    self::findNodeText($node, 'location'),
                ]);
                $rawStatus = $this->firstNonEmpty([
                    self::findNodeText($node, 'operationStatus'),
                    self::findNodeText($node, 'eventId'),
                    self::findNodeText($node, 'operationCode'),
                ]);

                $timestamp = $this->parseDateAndTime($dateStr, $timeStr);
                if ($description === '' && $timestamp === '' && $location === '' && $rawStatus === '') {
                    continue;
                }

                $events[] = new TrackingEventDto(
                    timestamp: $timestamp,
                    description: $description !== '' ? $description : $rawStatus,
                    location: $location,
                    rawStatus: $rawStatus,
                );
            }

            if ($events !== []) {
                break;
            }
        }

        return $events;
    }

    private function parseDateAndTime(?string $date, ?string $time): string
    {
        $d = trim((string) $date);
        $t = trim((string) $time);

        if ($d === '' && $t === '') {
            return '';
        }

        $combined = trim($d . ' ' . $t);
        $parsed = TurkishNormalizer::parseDate($combined);
        if ($parsed !== '') {
            return $parsed;
        }

        if ($d !== '') {
            $parsedDate = TurkishNormalizer::parseDate($d);
            if ($parsedDate !== '') {
                return $parsedDate;
            }
        }

        return $combined;
    }

    /**
     * @param list<?string> $candidates
     */
    private function firstNonEmpty(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== null && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private static function findNodeText(SimpleXMLElement $node, string $localName): ?string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_.-]/', '', $localName);
        if ($safeName === null || $safeName === '') {
            return null;
        }

        $result = $node->xpath('.//*[local-name()="' . $safeName . '"]');
        if (!is_array($result) || $result === []) {
            return null;
        }

        return trim((string) $result[0]);
    }
}
