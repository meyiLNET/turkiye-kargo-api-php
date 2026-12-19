<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class TrackingResult
{
    /**
     * @param list<TrackingEventDto> $events
     */
    public function __construct(
        public readonly string $trackingNumber,
        public readonly ShipmentStatus $status,
        public readonly string $statusDescription = '',
        public readonly array $events = [],
        public readonly ?string $trackingUrl = null,
        public readonly mixed $rawResponse = null,
    ) {
    }
}
