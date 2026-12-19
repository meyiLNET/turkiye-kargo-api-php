<?php
declare(strict_types=1);

/**
 * Sürat Kargo SOAP API Example (GonderiyiKargoyaGonderYeni, WebSiparisKodu, GonderiIptal).
 */

require __DIR__ . '/../autoload.php';

use MeyiLNET\TurkeyCargo\Drivers\SuratDriver;
use MeyiLNET\TurkeyCargo\Dto\AddressDto;
use MeyiLNET\TurkeyCargo\Dto\ParcelDto;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Support\CarrierException;

$driver = new SuratDriver([
    'environment'   => getenv('SURAT_ENV') ?: 'production',
    'username'      => getenv('SURAT_USERNAME') ?: 'YOUR_SURAT_USERNAME',
    'password'      => getenv('SURAT_PASSWORD') ?: 'YOUR_SURAT_PASSWORD',
    'customer_code' => getenv('SURAT_CUSTOMER_CODE') ?: '',
]);

try {
    $connection = $driver->testConnection();
    echo 'Connection: ' . ($connection['ok'] ? 'OK' : 'FAILED') . ' — ' . $connection['message'] . PHP_EOL;

    $request = new ShipmentRequest(
        orderId: 4001,
        orderNumber: 'ORD-2026-4001',
        referenceId: 'SRT-2026-4001',
        sender: new AddressDto(
            fullName: 'Example Store',
            phone: '5550000000',
            city: 'Eskişehir',
            district: 'Tepebaşı',
            addressLine: 'Örnek Mah. Örnek Cad. No:1',
        ),
        receiver: new AddressDto(
            fullName: 'Zeynep Aydın',
            phone: '5553334455',
            city: 'Bursa',
            district: 'Nilüfer',
            addressLine: 'Görükle Mah. Örnek Sok. No:8',
        ),
        parcel: new ParcelDto(pieceCount: 1, desi: 1.5, weightKg: 1.0, content: 'E-ticaret Siparişi'),
        paymentType: 'sender',
    );

    $result = $driver->createShipment($request);
    echo 'Tracking Number: ' . ($result->trackingNumber ?? 'Pending') . PHP_EOL;

    $tracking = $driver->trackShipment((string) ($result->trackingNumber ?? ''), $request->referenceId);
    echo 'Status: ' . $tracking->status . ' — ' . $tracking->statusMessage . PHP_EOL;
} catch (CarrierException $e) {
    echo 'Carrier Error: ' . $e->getMessage() . PHP_EOL;
}
