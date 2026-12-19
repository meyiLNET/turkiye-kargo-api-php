<?php
declare(strict_types=1);

/**
 * HepsiJET REST API Example (X-Auth-Token, sendDeliveryOrderEnhanced, ZPL Barcode, Tracking & Cancel).
 */

require __DIR__ . '/../autoload.php';

use MeyiLNET\TurkeyCargo\Drivers\HepsiJetDriver;
use MeyiLNET\TurkeyCargo\Dto\AddressDto;
use MeyiLNET\TurkeyCargo\Dto\ParcelDto;
use MeyiLNET\TurkeyCargo\Dto\ShipmentRequest;
use MeyiLNET\TurkeyCargo\Support\CarrierException;

$driver = new HepsiJetDriver([
    'environment'  => getenv('HEPSIJET_ENV') ?: 'sandbox', // 'sandbox' or 'production'
    'username'     => getenv('HEPSIJET_USERNAME') ?: 'YOUR_HEPSIJET_USERNAME',
    'password'     => getenv('HEPSIJET_PASSWORD') ?: 'YOUR_HEPSIJET_PASSWORD',
    'company_name' => getenv('HEPSIJET_COMPANY_NAME') ?: 'YOUR_COMPANY_NAME',
]);

try {
    $connection = $driver->testConnection();
    echo 'Connection: ' . ($connection['ok'] ? 'OK' : 'FAILED') . ' — ' . $connection['message'] . PHP_EOL;

    $request = new ShipmentRequest(
        orderId: 5001,
        orderNumber: 'ORD-2026-5001',
        referenceId: 'HJ-2026-5001',
        sender: new AddressDto(
            fullName: 'Example Store',
            phone: '5550000000',
            city: 'Eskişehir',
            district: 'Tepebaşı',
            addressLine: 'Örnek Mah. Örnek Cad. No:1',
        ),
        receiver: new AddressDto(
            fullName: 'Can Öztürk',
            firstName: 'Can',
            lastName: 'Öztürk',
            phone: '5554445566',
            email: 'customer@example.com',
            city: 'İstanbul',
            district: 'Beşiktaş',
            neighborhood: 'Sinanpaşa',
            addressLine: 'Barbaros Bulvarı No:15',
        ),
        parcel: new ParcelDto(pieceCount: 1, desi: 1.0, weightKg: 0.8, content: 'E-ticaret Siparişi'),
        paymentType: 'sender',
    );

    $result = $driver->createShipment($request);
    echo 'Tracking Number: ' . ($result->trackingNumber ?? 'N/A') . PHP_EOL;

    $label = $driver->getLabel($request->referenceId, $result->carrierShipmentId, $request->parcel->pieceCount);
    if ($label !== null) {
        echo 'Label Format: ' . $label->format . ' (' . strlen($label->content) . ' bytes)' . PHP_EOL;
    }

    $tracking = $driver->trackShipment((string) ($result->trackingNumber ?? ''), $request->referenceId);
    echo 'Status: ' . $tracking->status . ' — ' . $tracking->statusMessage . PHP_EOL;
} catch (CarrierException $e) {
    echo 'Carrier Error: ' . $e->getMessage() . PHP_EOL;
}
