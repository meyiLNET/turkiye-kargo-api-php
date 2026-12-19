# Turkey Cargo PHP 8.2+ — DHL eCommerce (MNG Kargo) & Yurtiçi Kargo API

Zero-dependency, strict-typed **PHP 8.2+** SDK & ready-to-run examples for **DHL eCommerce (MNG Kargo) API** (REST + SOAP) and **Yurtiçi Kargo KOPS Web Services (SOAP)**.

No bloated frameworks, no external Composer packages required — just clean PSR-4 PHP (`ext-curl`, `ext-simplexml`, `ext-dom`, `ext-mbstring`).

---

## Supported Carriers & Capabilities

| Carrier | Protocol | Auth | Create Shipment | ZPL Barcode | Track | Cancel |
| :--- | :--- | :--- | :---: | :---: | :---: | :---: |
| **DHL eCommerce (MNG Kargo)** | REST (ApiZone) | JWT Token + `X-IBM-Client-Id/Secret` | Yes | Yes | Yes | Yes |
| **DHL eCommerce (MNG Kargo)** | SOAP (`musterikargosiparis.asmx`) | Customer Number + Password | Yes | — | Yes | Yes |
| **Yurtiçi Kargo** | SOAP (`ShippingOrderDispatcherServices`) | `wsUserName` + `wsPassword` | Yes | — | Yes | Yes |

### Built-in Production Features
- **Zero external dependencies:** Works with Composer PSR-4 or standalone `require 'autoload.php';`.
- **Automatic JWT & CBS caching (DHL/MNG):** Caches JWT tokens with expiry margin and caches MNG CBS city/district lookups for 24 hours.
- **Turkish normalization (`TurkishNormalizer`):** Handles `İ/ı/Ş/ş/Ğ/ğ/Ç/ç/Ö/ö/Ü/ü` folding, 10-digit GSM phone normalization (`5XXXXXXXXX`), and Turkish date parsing.
- **Hardened HTTP & XML:** Built-in SSRF public-URL guard, strict SSL verification, `LIBXML_NONET` XML parsing, and automatic secret redaction (`HttpClient::redactPayload()`) in exception payloads.

---

## Requirements

- **PHP 8.2+**
- Extensions: `curl`, `dom`, `mbstring`, `simplexml`

---

## Quick Start

### 1. Clone or Require
```bash
git clone https://github.com/meyiLNET/turkey-cargo-php.git
cd turkey-cargo-php
cp .env.example .env
```

Or include directly without Composer:
```php
require __DIR__ . '/autoload.php';
```

### 2. DHL eCommerce / MNG Kargo API Example (REST & SOAP)
```php
use MeyiLNET\TurkeyCargo\Drivers\DhlMngDriver;
use MeyiLNET\TurkeyCargo\Dto\{AddressDto, ParcelDto, ShipmentRequest};

$driver = new DhlMngDriver([
    'environment'     => 'sandbox', // 'sandbox' | 'production'
    'api_mode'        => 'rest',    // 'rest' (ApiZone JWT + ZPL) | 'soap'
    'customer_number' => 'YOUR_CUSTOMER_NUMBER',
    'password'        => 'YOUR_PASSWORD',
    'client_id'       => 'YOUR_IBM_CLIENT_ID',
    'client_secret'   => 'YOUR_IBM_CLIENT_SECRET',
]);

$result = $driver->createShipment(new ShipmentRequest(
    orderId: 1001,
    orderNumber: 'ORD-1001',
    referenceId: 'REF-1001',
    sender: new AddressDto(fullName: 'Store Name', phone: '5550000000', city: 'Eskişehir', district: 'Tepebaşı', addressLine: 'Örnek Mah. No:1'),
    receiver: new AddressDto(fullName: 'Ahmet Yılmaz', phone: '5551112233', city: 'İstanbul', district: 'Kadıköy', addressLine: 'Caferağa Mah. No:10'),
    parcel: new ParcelDto(pieceCount: 1, desi: 2.0, weightKg: 1.5, content: 'Sipariş'),
));

$label = $driver->getLabel('REF-1001', $result->carrierShipmentId);
```

See full runnable script: [`examples/dhl-mng-example.php`](./examples/dhl-mng-example.php)

---

### 3. Yurtiçi Kargo KOPS SOAP API Example
```php
use MeyiLNET\TurkeyCargo\Drivers\YurticiDriver;
use MeyiLNET\TurkeyCargo\Dto\{AddressDto, ParcelDto, ShipmentRequest};

$driver = new YurticiDriver([
    'environment'   => 'sandbox', // 'sandbox' | 'production'
    'ws_user_name'  => 'YOUR_WS_USERNAME',
    'ws_password'   => 'YOUR_WS_PASSWORD',
    'user_language' => 'TR',
]);

$result = $driver->createShipment(new ShipmentRequest(
    orderId: 2001,
    orderNumber: 'ORD-2001',
    referenceId: 'YK-2001',
    sender: new AddressDto(fullName: 'Store Name', phone: '5550000000', city: 'Eskişehir', district: 'Tepebaşı', addressLine: 'Örnek Mah. No:1'),
    receiver: new AddressDto(fullName: 'Ayşe Demir', phone: '5559998877', city: 'Ankara', district: 'Çankaya', addressLine: 'Kızılay Mah. No:25'),
    parcel: new ParcelDto(pieceCount: 1, desi: 1.0, weightKg: 1.0, content: 'Sipariş'),
));

$tracking = $driver->trackShipment((string) $result->trackingNumber, 'YK-2001');
```

See full runnable script: [`examples/yurtici-example.php`](./examples/yurtici-example.php)

---

## Official API Endpoints Used

- **DHL eCommerce / MNG Kargo REST:**
  - Sandbox: `https://testapi.mngkargo.com.tr`
  - Production: `https://api.mngkargo.com.tr`
- **DHL eCommerce / MNG Kargo SOAP:**
  - Sandbox: `https://service.mngkargo.com.tr/tservis/musterikargosiparis.asmx`
  - Production: `https://service.mngkargo.com.tr/musterikargosiparis/musterikargosiparis.asmx`
- **Yurtiçi Kargo KOPS SOAP:**
  - Sandbox: `http://testwebservices.yurticikargo.com:9090/KOPSWebServices/ShippingOrderDispatcherServices`
  - Production: `https://ws.yurticikargo.com/KOPSWebServices/ShippingOrderDispatcherServices`

---

## Türkçe Özet

Bu repo, Türkiye’deki e-ticaret projeleri için **DHL eCommerce (MNG Kargo) API** (hem yeni REST ApiZone/JWT/ZPL barkod hem eski SOAP servisi) ve **Yurtiçi Kargo KOPS SOAP API** entegrasyonlarını **bağımlılıksız, strict PHP 8.2+** ile sunar. Gönderi oluşturma, ZPL barkod alma, kargo takip ve iptal işlemlerini tek bir `CarrierDriverInterface` arayüzü altında çalıştırabilirsiniz.

---

## License

MIT © [Mert YILDIZ (meyiLNET)](https://meyil.net)
