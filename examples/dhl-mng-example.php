<?php
declare(strict_types=1);

/**
 * DHL eCommerce (MNG Kargo) PHP 8.2+ API Example
 * Supports both REST API (JWT + CBS City/District lookup + ZPL Barcode)
 * and Legacy SOAP API (musterikargosiparis.asmx).
 */

require __DIR__ . '/../autoload.php';

use MeyiLNET\TurkeyCargo\Drivers\DhlMngDriver;
use MeyiLNET\TurkeyCargo\Dto\AddressDto;
use MeyiLNET\TurkeyCargo\Dto\ParcelDto;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Support\CarrierException;

$driver = new DhlMngDriver([
    'environment'     => getenv('DHL_MNG_ENV') ?: 'sandbox', // 'sandbox' or 'production'
    'api_mode'        => getenv('DHL_MNG_API_MODE') ?: 'rest', // 'rest' or 'soap'
    'customer_number' => getenv('DHL_MNG_CUSTOMER_NUMBER') ?: 'YOUR_CUSTOMER_NUMBER',
    'password'        => getenv('DHL_MNG_PASSWORD') ?: 'YOUR_PASSWORD',
    'client_id'       => getenv('DHL_MNG_CLIENT_ID') ?: 'YOUR_IBM_CLIENT_ID',
    'client_secret'   => getenv('DHL_MNG_CLIENT_SECRET') ?: 'YOUR_IBM_CLIENT_SECRET',
    'identity_type'   => 1,
]);

try {
    // 1. Test API credentials / JWT token generation
    $connection = $driver->testConnection();
    echo 'Connection: ' . ($connection['ok'] ? 'OK' : 'FAILED') . ' — ' . $connection['message'] . PHP_EOL;

    // 2. Build a shipment request
    $request = new ShipmentRequest(
        orderId: 1001,
        orderNumber: 'ORD-2026-1001',
        referenceId: 'REF-2026-1001',
        sender: new AddressDto(
            fullName: 'Example Store',
            phone: '5550000000',
            email: 'sender@example.com',
            city: 'Eskişehir',
            district: 'Tepebaşı',
            addressLine: 'Örnek Mah. Örnek Cad. No:1',
        ),
        receiver: new AddressDto(
            fullName: 'Ahmet Yılmaz',
            firstName: 'Ahmet',
            lastName: 'Yılmaz',
            phone: '5551112233',
            email: 'customer@example.com',
            city: 'İstanbul',
            district: 'Kadıköy',
            addressLine: 'Caferağa Mah. Moda Cad. No:10 D:4',
        ),
        parcel: new ParcelDto(
            pieceCount: 1,
            desi: 2.0,
            weightKg: 1.5,
            content: 'E-ticaret Siparişi',
        ),
        paymentType: 'sender', // 'sender' or 'receiver'
        codAmount: 0.0,
    );

    // 3. Create shipment
    $result = $driver->createShipment($request);
    echo 'Tracking Number: ' . ($result->trackingNumber ?? 'N/A') . PHP_EOL;
    echo 'Tracking URL: ' . ($driver->getPublicTrackingUrl((string) $result->trackingNumber) ?? 'N/A') . PHP_EOL;

    // 4. Fetch ZPL barcode label (REST mode)
    $label = $driver->getLabel($request->referenceId, $result->carrierShipmentId, $request->parcel->pieceCount);
    if ($label !== null) {
        echo 'Label Format: ' . $label->format . ' (' . strlen($label->content) . ' bytes)' . PHP_EOL;
    }

    // 5. Track shipment
    $tracking = $driver->trackShipment((string) $result->trackingNumber, $request->referenceId);
    echo 'Status: ' . $tracking->status . ' — ' . $tracking->statusMessage . PHP_EOL;

    // 6. Cancel shipment (optional)
    // $cancel = $driver->cancelShipment((string) $result->trackingNumber, $request->referenceId);
} catch (CarrierException $e) {
    echo 'Carrier Error: ' . $e->getMessage() . PHP_EOL;
    echo 'HTTP Status: ' . ($e->getHttpStatus() ?? 0) . PHP_EOL;
}
