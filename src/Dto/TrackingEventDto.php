<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class TrackingEventDto
{
    public function __construct(
        public readonly string $timestamp,
        public readonly string $description,
        public readonly string $location = '',
        public readonly string $rawStatus = '',
    ) {
    }

    /**
     * @return array{timestamp: string, description: string, location: string, raw_status: string}
     */
    public function toArray(): array
    {
        return [
            'timestamp'   => $this->timestamp,
            'description' => $this->description,
            'location'    => $this->location,
            'raw_status'  => $this->rawStatus,
        ];
    }
}
