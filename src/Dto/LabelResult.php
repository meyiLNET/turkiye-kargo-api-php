<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

final class LabelResult
{
    public function __construct(
        public readonly string $format,
        public readonly string $content,
        public readonly string $barcodeValue = '',
        public readonly string $fileExtension = 'zpl',
    ) {
    }
}
