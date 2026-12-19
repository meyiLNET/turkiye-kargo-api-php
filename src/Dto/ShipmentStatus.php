<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Dto;

enum ShipmentStatus: string
{
    case Created = 'created';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case Exception = 'exception';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case Unknown = 'unknown';

    public function labelTr(): string
    {
        return match ($this) {
            self::Created => 'Kargo Oluşturuldu',
            self::InTransit => 'Transfer Sürecinde',
            self::OutForDelivery => 'Dağıtımda',
            self::Delivered => 'Teslim Edildi',
            self::Exception => 'Teslimat Sorunu',
            self::Returned => 'İade Edildi',
            self::Cancelled => 'İptal Edildi',
            self::Unknown => 'Bilinmiyor',
        };
    }

    public function pillClass(): string
    {
        return match ($this) {
            self::Created => 'pill-info',
            self::InTransit => 'pill-primary',
            self::OutForDelivery => 'pill-warning',
            self::Delivered => 'pill-success',
            self::Exception => 'pill-danger',
            self::Returned => 'pill-secondary',
            self::Cancelled => 'pill-muted',
            self::Unknown => 'pill-secondary',
        };
    }

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Delivered, self::Returned, self::Cancelled => true,
            default => false,
        };
    }

    public static function fromString(string $val): self
    {
        $normalized = strtolower(trim($val));
        if ($normalized === '') {
            return self::Unknown;
        }

        $direct = self::tryFrom($normalized);
        if ($direct !== null) {
            return $direct;
        }

        $folded = strtr($normalized, [
            'ç' => 'c', 'ğ' => 'g', 'ı' => 'i', 'İ' => 'i',
            'ö' => 'o', 'ş' => 's', 'ü' => 'u',
        ]);

        return match (true) {
            str_contains($folded, 'cancel') || str_contains($folded, 'iptal') => self::Cancelled,
            str_contains($folded, 'return') || str_contains($folded, 'iade') => self::Returned,
            str_contains($folded, 'deliver') && !str_contains($folded, 'out_for') && !str_contains($folded, 'out for') && !str_contains($folded, 'undeliver') => self::Delivered,
            str_contains($folded, 'teslim edil') && !str_contains($folded, 'teslim edileme') => self::Delivered,
            str_contains($folded, 'out_for_delivery') || str_contains($folded, 'out for delivery') || str_contains($folded, 'dagitim') => self::OutForDelivery,
            str_contains($folded, 'transit') || str_contains($folded, 'transfer') || str_contains($folded, 'yolda') || str_contains($folded, 'sube') || str_contains($folded, 'aktarma') => self::InTransit,
            str_contains($folded, 'exception') || str_contains($folded, 'problem') || str_contains($folded, 'teslim edileme') || str_contains($folded, 'hata') || str_contains($folded, 'hasar') => self::Exception,
            str_contains($folded, 'create') || str_contains($folded, 'olustur') || str_contains($folded, 'kabul') || str_contains($folded, 'hazir') => self::Created,
            default => self::Unknown,
        };
    }
}
