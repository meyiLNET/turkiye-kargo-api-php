<?php
declare(strict_types=1);

/**
 * Aras Kargo SOAP API Example (SetOrder, GetQueryJSON, CancelDispatch).
 */

require __DIR__ . '/../autoload.php';

use MeyiLNET\TurkeyCargo\Drivers\ArasDriver;
use MeyiLNET\TurkeyCargo\Dto\AddressDto;
use MeyiLNET\TurkeyCargo\Dto\ParcelDto;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Support\CarrierException;

$driver = new ArasDriver([
    'environment'    => getenv('ARAS_ENV') ?: 'sandbox', // 'sandbox' or 'production'
    'username'       => getenv('ARAS_USERNAME') ?: 'YOUR_ARAS_USERNAME',
    'password'       => getenv('ARAS_PASSWORD') ?: 'YOUR_ARAS_PASSWORD',
    'customer_code'  => getenv('ARAS_CUSTOMER_CODE') ?: 'YOUR_CUSTOMER_CODE',
    'query_username' => getenv('ARAS_QUERY_USERNAME') ?: '', // optional separate query credentials
    'query_password' => getenv('ARAS_QUERY_PASSWORD') ?: '',
]);

try {
    $connection = $driver->testConnection();
    echo 'Connection: ' . ($connection['ok'] ? 'OK' : 'FAILED') . ' — ' . $connection['message'] . PHP_EOL;

    $request = new ShipmentRequest(
        orderId: 3001,
        orderNumber: 'ORD-2026-3001',
        referenceId: 'ARAS-2026-3001',
        sender: new AddressDto(
            fullName: 'Example Store',
            phone: '5550000000',
            city: 'Eskişehir',
            district: 'Tepebaşı',
            addressLine: 'Örnek Mah. Örnek Cad. No:1',
        ),
        receiver: new AddressDto(
            fullName: 'Mehmet Kaya',
            phone: '5552223344',
            city: 'İzmir',
            district: 'Konak',
            addressLine: 'Alsancak Mah. Kıbrıs Şehitleri Cad. No:12',
        ),
        parcel: new ParcelDto(pieceCount: 1, desi: 2.0, weightKg: 1.2, content: 'E-ticaret Siparişi'),
        paymentType: 'sender',
    );

    $result = $driver->createShipment($request);
    echo 'Tracking Number: ' . ($result->trackingNumber ?? 'Pending') . PHP_EOL;

    $tracking = $driver->trackShipment((string) ($result->trackingNumber ?? ''), $request->referenceId);
    echo 'Status: ' . $tracking->status . ' — ' . $tracking->statusMessage . PHP_EOL;
} catch (CarrierException $e) {
    echo 'Carrier Error: ' . $e->getMessage() . PHP_EOL;
}
