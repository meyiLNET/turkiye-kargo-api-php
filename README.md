# Turkey Cargo PHP 8.2+ SDK — DHL (MNG), Yurtiçi, Aras, Sürat & HepsiJET API

Zero-dependency, strict-typed **PHP 8.2+** SDK & runnable examples for Turkey’s 5 major cargo APIs under a single `CarrierDriverInterface`:

- **DHL eCommerce (MNG Kargo) API** — REST (ApiZone JWT + CBS + ZPL Barcode) & Legacy SOAP
- **Yurtiçi Kargo API** — KOPS Web Services SOAP (`createShipment`, `queryShipment`, `cancelShipment`)
- **Aras Kargo API** — SOAP (`SetOrder`, `GetQueryJSON`, `CancelDispatch`)
- **Sürat Kargo API** — SOAP (`GonderiyiKargoyaGonderYeni`, `WebSiparisKodu`, `GonderiIptal`)
- **HepsiJET API** — REST (`X-Auth-Token`, `sendDeliveryOrderEnhanced`, ZPL Barcode, Tracking & Cancel)

No bloated frameworks, no external Composer packages required — just clean PSR-4 PHP (`ext-curl`, `ext-simplexml`, `ext-dom`, `ext-mbstring`).

---

## Supported Carriers & Capabilities

| Carrier | Protocol | Auth | Create | ZPL Barcode | Track | Cancel | Example |
| :--- | :--- | :--- | :---: | :---: | :---: | :---: | :--- |
| **DHL eCommerce (MNG)** | REST (ApiZone) | JWT + `X-IBM-Client-Id/Secret` | Yes | Yes | Yes | Yes | [`dhl-mng-example.php`](./examples/dhl-mng-example.php) |
| **DHL eCommerce (MNG)** | SOAP | Customer Number + Password | Yes | — | Yes | Yes | [`dhl-mng-example.php`](./examples/dhl-mng-example.php) |
| **Yurtiçi Kargo** | SOAP (KOPS) | `wsUserName` + `wsPassword` | Yes | — | Yes | Yes | [`yurtici-example.php`](./examples/yurtici-example.php) |
| **Aras Kargo** | SOAP | Username + Password + Customer Code | Yes | — | Yes | Yes | [`aras-example.php`](./examples/aras-example.php) |
| **Sürat Kargo** | SOAP | Username + Password | Yes | — | Yes | Yes | [`surat-example.php`](./examples/surat-example.php) |
| **HepsiJET** | REST | `X-Auth-Token` (Basic Auth login) | Yes | Yes | Yes | Yes | [`hepsijet-example.php`](./examples/hepsijet-example.php) |

### Built-in Production Features
- **Unified Interface (`CarrierDriverInterface`):** Swap carriers without rewriting your order pipeline (`createShipment`, `getLabel`, `trackShipment`, `cancelShipment`, `testConnection`).
- **Zero external dependencies:** Works with Composer PSR-4 or standalone `require 'autoload.php';`.
- **Automatic Token & CBS Caching:** Caches JWT / `X-Auth-Token` credentials with expiry margin and caches DHL/MNG CBS city/district lists for 24 hours.
- **Turkish Normalization (`TurkishNormalizer`):** Handles `İ/ı/Ş/ş/Ğ/ğ/Ç/ç/Ö/ö/Ü/ü` folding, 10-digit GSM phone normalization (`5XXXXXXXXX`), and Turkish date parsing.
- **Hardened HTTP & XML:** Built-in SSRF public-URL guard, strict SSL verification, `LIBXML_NONET` XML parsing, and automatic secret redaction (`HttpClient::redactPayload()`) in exception payloads.

---

## Requirements

- **PHP 8.2+**
- Extensions: `curl`, `dom`, `mbstring`, `simplexml`

---

## Quick Start

```bash
git clone https://github.com/meyiLNET/turkey-cargo-php.git
cd turkey-cargo-php
cp .env.example .env
```

Or include directly without Composer:
```php
require __DIR__ . '/autoload.php';
```

### Example: DHL eCommerce (MNG Kargo) REST API
```php
use MeyiLNET\TurkeyCargo\Drivers\DhlMngDriver;
use MeyiLNET\TurkeyCargo\Dto\{AddressDto, ParcelDto, ShipmentRequest};

$driver = new DhlMngDriver([
    'environment'     => 'sandbox', // 'sandbox' | 'production'
    'api_mode'        => 'rest',    // 'rest' | 'soap'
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

### Switching to Yurtiçi, Aras, Sürat, or HepsiJET
Every driver implements the same `CarrierDriverInterface` and accepts the same `ShipmentRequest` DTO:
- [`examples/dhl-mng-example.php`](./examples/dhl-mng-example.php)
- [`examples/yurtici-example.php`](./examples/yurtici-example.php)
- [`examples/aras-example.php`](./examples/aras-example.php)
- [`examples/surat-example.php`](./examples/surat-example.php)
- [`examples/hepsijet-example.php`](./examples/hepsijet-example.php)

---

## Türkçe Özet

Bu repo, Türkiye’deki e-ticaret ve yazılım projeleri için **DHL eCommerce (MNG Kargo) API**, **Yurtiçi Kargo API**, **Aras Kargo API**, **Sürat Kargo API** ve **HepsiJET API** entegrasyonlarını **harici bağımlılık olmadan, strict PHP 8.2+** ile tek bir `CarrierDriverInterface` arayüzü altında sunar. Gönderi oluşturma, ZPL barkod alma, kargo takip ve iptal işlemlerini doğrudan kullanabilirsiniz.

---

## License

MIT © [Mert YILDIZ (meyiLNET)](https://meyil.net)
