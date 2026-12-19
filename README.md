# Türkiye Kargo API PHP 8.2+ SDK — DHL (MNG), Yurtiçi, Aras, Sürat & HepsiJET

**[English Documentation (README.en.md)](./README.en.md)**

Türkiye’deki 5 büyük kargo firması için **sıfır harici bağımlılıklı, strict-typed PHP 8.2+** kargo entegrasyon kütüphanesi ve çalışan örnek kodlar:

- **DHL eCommerce (MNG Kargo) API** — Yeni REST ApiZone (JWT + CBS il/ilçe + ZPL barkod) ve eski SOAP servisi
- **Yurtiçi Kargo API** — KOPS Web Services SOAP (`createShipment`, `queryShipment`, `cancelShipment`)
- **Aras Kargo API** — SOAP (`SetOrder`, `GetQueryJSON`, `CancelDispatch`)
- **Sürat Kargo API** — SOAP (`GonderiyiKargoyaGonderYeni`, `WebSiparisKodu`, `GonderiIptal`)
- **HepsiJET API** — REST (`X-Auth-Token`, `sendDeliveryOrderEnhanced`, ZPL barkod, takip ve iptal)

Framework veya harici Composer paketi gerektirmez. Yalnızca standart PHP 8.2+ eklentileri (`curl`, `dom`, `mbstring`, `simplexml`) ile çalışır.

---

## Desteklenen Kargo Firmaları ve Özellikler

| Kargo Firması | Protokol | Kimlik Doğrulama | Gönderi Oluştur | ZPL Barkod | Takip | İptal | Örnek Kod |
| :--- | :--- | :--- | :---: | :---: | :---: | :---: | :--- |
| **DHL eCommerce (MNG)** | REST (ApiZone) | JWT + `X-IBM-Client-Id/Secret` | Evet | Evet | Evet | Evet | [`dhl-mng-example.php`](./examples/dhl-mng-example.php) |
| **DHL eCommerce (MNG)** | SOAP | Müşteri No + Şifre | Evet | — | Evet | Evet | [`dhl-mng-example.php`](./examples/dhl-mng-example.php) |
| **Yurtiçi Kargo** | SOAP (KOPS) | `wsUserName` + `wsPassword` | Evet | — | Evet | Evet | [`yurtici-example.php`](./examples/yurtici-example.php) |
| **Aras Kargo** | SOAP | Kullanıcı Adı + Şifre + Müşteri Kodu | Evet | — | Evet | Evet | [`aras-example.php`](./examples/aras-example.php) |
| **Sürat Kargo** | SOAP | Kullanıcı Adı + Şifre | Evet | — | Evet | Evet | [`surat-example.php`](./examples/surat-example.php) |
| **HepsiJET** | REST | `X-Auth-Token` (Basic Auth giriş) | Evet | Evet | Evet | Evet | [`hepsijet-example.php`](./examples/hepsijet-example.php) |

### Öne Çıkan Özellikler
- **Tek Arayüz (`CarrierDriverInterface`):** Tüm kargo firmaları aynı metotlarla çalışır (`createShipment`, `getLabel`, `trackShipment`, `cancelShipment`, `testConnection`).
- **Bağımlılıksız Kurulum:** Composer PSR-4 ile veya Composer kullanmadan doğrudan `require 'autoload.php';` ile projenize ekleyebilirsiniz.
- **Otomatik Token ve İl/İlçe Önbelleği:** DHL/MNG ve HepsiJET token’larını süre dolmadan önbellekten kullanır; MNG CBS il/ilçe listesini 24 saat saklar.
- **Türkçe Normalizasyon (`TurkishNormalizer`):** Türkçe karakter dönüşümü, 10 haneli cep telefonu biçimlendirme (`5XXXXXXXXX`) ve tarih ayrıştırma hazırdır.
- **Güvenli HTTP ve XML:** SSRF korumalı URL doğrulaması, SSL sertifika kontrolü, `LIBXML_NONET` XML ayrıştırma ve hata kayıtlarında otomatik şifre/token maskeleme (`HttpClient::redactPayload()`) içerir.

---

## Gereksinimler

- **PHP 8.2+**
- PHP eklentileri: `curl`, `dom`, `mbstring`, `simplexml`

---

## Hızlı Başlangıç

```bash
git clone https://github.com/meyiLNET/turkiye-kargo-api-php.git
cd turkiye-kargo-api-php
cp .env.example .env
```

Composer kullanmıyorsanız doğrudan dahil edebilirsiniz:
```php
require __DIR__ . '/autoload.php';
```

### Örnek 1: DHL eCommerce (MNG Kargo) API (REST & SOAP)
```php
use MeyiLNET\TurkeyCargo\Drivers\DhlMngDriver;
use MeyiLNET\TurkeyCargo\Dto\{AddressDto, ParcelDto, ShipmentRequest};

$driver = new DhlMngDriver([
    'environment'     => 'sandbox', // 'sandbox' veya 'production'
    'api_mode'        => 'rest',    // 'rest' (ApiZone JWT + ZPL) veya 'soap'
    'customer_number' => 'MUSTERI_NO',
    'password'        => 'SIFRE',
    'client_id'       => 'IBM_CLIENT_ID',
    'client_secret'   => 'IBM_CLIENT_SECRET',
]);

$result = $driver->createShipment(new ShipmentRequest(
    orderId: 1001,
    orderNumber: 'ORD-1001',
    referenceId: 'REF-1001',
    sender: new AddressDto(fullName: 'Mağaza Adı', phone: '5550000000', city: 'Eskişehir', district: 'Tepebaşı', addressLine: 'Örnek Mah. No:1'),
    receiver: new AddressDto(fullName: 'Ahmet Yılmaz', phone: '5551112233', city: 'İstanbul', district: 'Kadıköy', addressLine: 'Caferağa Mah. No:10'),
    parcel: new ParcelDto(pieceCount: 1, desi: 2.0, weightKg: 1.5, content: 'Sipariş'),
));

$label = $driver->getLabel('REF-1001', $result->carrierShipmentId);
```

### Örnek 2: Yurtiçi Kargo KOPS SOAP API
```php
use MeyiLNET\TurkeyCargo\Drivers\YurticiDriver;
use MeyiLNET\TurkeyCargo\Dto\{AddressDto, ParcelDto, ShipmentRequest};

$driver = new YurticiDriver([
    'environment'   => 'sandbox', // 'sandbox' veya 'production'
    'ws_user_name'  => 'KOPS_KULLANICI_ADI',
    'ws_password'   => 'KOPS_SIFRE',
    'user_language' => 'TR',
]);

$result = $driver->createShipment(new ShipmentRequest(
    orderId: 2001,
    orderNumber: 'ORD-2001',
    referenceId: 'YK-2001',
    sender: new AddressDto(fullName: 'Mağaza Adı', phone: '5550000000', city: 'Eskişehir', district: 'Tepebaşı', addressLine: 'Örnek Mah. No:1'),
    receiver: new AddressDto(fullName: 'Ayşe Demir', phone: '5559998877', city: 'Ankara', district: 'Çankaya', addressLine: 'Kızılay Mah. No:25'),
    parcel: new ParcelDto(pieceCount: 1, desi: 1.0, weightKg: 1.0, content: 'Sipariş'),
));

$tracking = $driver->trackShipment((string) $result->trackingNumber, 'YK-2001');
```

### Tüm Çalışan Örnek Dosyalar
Her sürücü aynı `CarrierDriverInterface` ve `ShipmentRequest` yapısını kullanır:
- [`examples/dhl-mng-example.php`](./examples/dhl-mng-example.php) — DHL eCommerce / MNG Kargo
- [`examples/yurtici-example.php`](./examples/yurtici-example.php) — Yurtiçi Kargo
- [`examples/aras-example.php`](./examples/aras-example.php) — Aras Kargo
- [`examples/surat-example.php`](./examples/surat-example.php) — Sürat Kargo
- [`examples/hepsijet-example.php`](./examples/hepsijet-example.php) — HepsiJET

---

## Lisans

MIT © [Mert YILDIZ (meyiLNET)](https://meyil.net)
