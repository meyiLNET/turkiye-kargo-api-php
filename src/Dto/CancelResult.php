<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class CancelResult
{
    public function __construct(
        public readonly string $trackingNumber,
        public readonly bool $cancelled,
        public readonly string $message = '',
        public readonly mixed $rawResponse = null,
    ) {
    }
}
