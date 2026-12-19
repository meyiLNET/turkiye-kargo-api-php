<?php
declare(strict_types=1);

/**
 * Yurtiçi Kargo KOPS Web Services (SOAP) PHP 8.2+ API Example
 * Supports createShipment, queryShipment, and cancelShipment.
 */

require __DIR__ . '/../autoload.php';

use MeyiLNET\TurkeyCargo\Drivers\YurticiDriver;
use MeyiLNET\TurkeyCargo\Dto\AddressDto;
use MeyiLNET\TurkeyCargo\Dto\ParcelDto;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Support\CarrierException;

$driver = new YurticiDriver([
    'environment'   => getenv('YURTICI_ENV') ?: 'sandbox', // 'sandbox' or 'production'
    'ws_user_name'  => getenv('YURTICI_WS_USER') ?: 'YOUR_WS_USERNAME',
    'ws_password'   => getenv('YURTICI_WS_PASSWORD') ?: 'YOUR_WS_PASSWORD',
    'user_language' => getenv('YURTICI_LANGUAGE') ?: 'TR',
]);

try {
    // 1. Test KOPS SOAP credentials
    $connection = $driver->testConnection();
    echo 'Connection: ' . ($connection['ok'] ? 'OK' : 'FAILED') . ' — ' . $connection['message'] . PHP_EOL;

    // 2. Build a shipment request
    $request = new ShipmentRequest(
        orderId: 2001,
        orderNumber: 'ORD-2026-2001',
        referenceId: 'YK-2026-2001',
        sender: new AddressDto(
            fullName: 'Example Store',
            phone: '5550000000',
            email: 'sender@example.com',
            city: 'Eskişehir',
            district: 'Tepebaşı',
            addressLine: 'Örnek Mah. Örnek Cad. No:1',
        ),
        receiver: new AddressDto(
            fullName: 'Ayşe Demir',
            firstName: 'Ayşe',
            lastName: 'Demir',
            phone: '5559998877',
            email: 'customer@example.com',
            city: 'Ankara',
            district: 'Çankaya',
            addressLine: 'Kızılay Mah. Atatürk Bulvarı No:25',
        ),
        parcel: new ParcelDto(
            pieceCount: 1,
            desi: 1.0,
            weightKg: 1.0,
            content: 'E-ticaret Siparişi',
        ),
        paymentType: 'sender',
        codAmount: 0.0,
    );

    // 3. Create shipment via KOPS createShipment
    $result = $driver->createShipment($request);
    echo 'Cargo Key / Reference: ' . $request->referenceId . PHP_EOL;
    echo 'Tracking Number: ' . ($result->trackingNumber ?? 'Pending branch scan') . PHP_EOL;

    // 4. Track shipment via KOPS queryShipment
    $tracking = $driver->trackShipment((string) ($result->trackingNumber ?? ''), $request->referenceId);
    echo 'Status: ' . $tracking->status . ' — ' . $tracking->statusMessage . PHP_EOL;

    // 5. Cancel shipment via KOPS cancelShipment (optional)
    // $cancel = $driver->cancelShipment((string) ($result->trackingNumber ?? ''), $request->referenceId);
} catch (CarrierException $e) {
    echo 'Carrier Error: ' . $e->getMessage() . PHP_EOL;
    echo 'HTTP Status: ' . ($e->getHttpStatus() ?? 0) . PHP_EOL;
}
