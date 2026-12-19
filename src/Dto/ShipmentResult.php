<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class ShipmentResult
{
    public function __construct(
        public readonly string $carrierShipmentId,
        public readonly string $referenceId,
        public readonly string $trackingNumber,
        public readonly string $barcodeValue,
        public readonly ?string $trackingUrl = null,
        public readonly ?LabelResult $label = null,
        public readonly mixed $rawResponse = null,
    ) {
    }
}
