<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Contracts;

use MeyiLNET\TurkeyCargo\Dto\CancelResult;
use MeyiLNET\TurkeyCargo\Dto\LabelResult;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Dto\ShipmentResult;
use MeyiLNET\TurkeyCargo\Dto\TrackingResult;

interface CarrierDriverInterface
{
    public function getCode(): string;

    public function getDisplayName(): string;

    /**
     * @return array<string, bool>
     */
    public function getCapabilities(): array;

    public function getPublicTrackingUrl(string $trackingNumber): ?string;

    /**
     * @return array{valid: bool, errors: list<string>}
     */
    public function validateConfig(): array;

    /**
     * @return array{ok: bool, message: string, details?: array<string, mixed>}
     */
    public function testConnection(): array;

    public function createShipment(ShipmentRequest $request): ShipmentResult;

    public function getLabel(string $referenceId, ?string $carrierShipmentId = null, int $pieceCount = 1): ?LabelResult;

    public function trackShipment(string $trackingNumber, ?string $referenceId = null): TrackingResult;

    public function cancelShipment(string $trackingNumber, ?string $referenceId = null): CancelResult;
}
