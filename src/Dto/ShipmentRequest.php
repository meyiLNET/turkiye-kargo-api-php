<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class ShipmentRequest
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly string $referenceId,
        public readonly AddressDto $sender,
        public readonly AddressDto $receiver,
        public readonly ParcelDto $parcel,
        public readonly string $paymentType = 'sender',
        public readonly float $codAmount = 0.0,
        public readonly string $note = '',
        public readonly float $orderTotal = 0.0,
    ) {
    }
}
