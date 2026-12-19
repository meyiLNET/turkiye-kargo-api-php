<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Support;

use RuntimeException;
use Throwable;

final class CarrierException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $carrierCode = '',
        private readonly ?int $httpStatus = null,
        private readonly ?string $rawResponse = null,
        private readonly ?string $requestPayload = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getCarrierCode(): string
    {
        return $this->carrierCode;
    }

    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }

    public function getRawResponse(): ?string
    {
        return $this->rawResponse;
    }

    public function getRequestPayload(): ?string
    {
        return $this->requestPayload;
    }
}
