<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class ParcelDto
{
    public function __construct(
        public readonly int $pieceCount = 1,
        public readonly float $desi = 1.0,
        public readonly float $weightKg = 1.0,
        public readonly string $content = '',
    ) {
    }
}
