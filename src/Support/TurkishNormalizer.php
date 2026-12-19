<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Support;

use DateTimeImmutable;
use Throwable;

final class TurkishNormalizer
{
    public static function fold(string $v): string
    {
        $mapped = strtr(trim($v), [
            'Ç' => 'c', 'ç' => 'c',
            'Ğ' => 'g', 'ğ' => 'g',
            'İ' => 'i', 'I' => 'i', 'ı' => 'i',
            'Ö' => 'o', 'ö' => 'o',
            'Ş' => 's', 'ş' => 's',
            'Ü' => 'u', 'ü' => 'u',
        ]);
        $lower = mb_strtolower($mapped, 'UTF-8');

        return trim((string) preg_replace('/\s+/', ' ', $lower));
    }

    public static function upperTr(string $v): string
    {
        $mapped = strtr($v, [
            'i' => 'İ',
            'ı' => 'I',
            'ç' => 'Ç',
            'ğ' => 'Ğ',
            'ö' => 'Ö',
            'ş' => 'Ş',
            'ü' => 'Ü',
        ]);

        return mb_strtoupper($mapped, 'UTF-8');
    }

    /**
     * Normalize a Turkish phone number into 10-digit 5XXXXXXXXX mobile format where possible.
     */
    public static function normalizePhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);
        if ($digits === '') {
            return '';
        }

        if (str_starts_with($digits, '0090') && strlen($digits) >= 14) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '90') && strlen($digits) === 12) {
            $digits = substr($digits, 2);
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) > 10 && str_starts_with(substr($digits, -10), '5')) {
            return substr($digits, -10);
        }

        return $digits;
    }

    /**
     * Split a full name into first and last name segments.
     *
     * @return array{first: string, last: string}
     */
    public static function splitFullName(string $fullName): array
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $fullName));
        if ($clean === '') {
            return ['first' => '', 'last' => ''];
        }

        $parts = explode(' ', $clean);
        if (count($parts) === 1) {
            return ['first' => $parts[0], 'last' => $parts[0]];
        }

        $last = (string) array_pop($parts);

        return [
            'first' => implode(' ', $parts),
            'last'  => $last,
        ];
    }

    /**
     * Parse common Turkish and ISO-8601 date strings into `Y-m-d H:i:s`.
     */
    public static function parseDate(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        $formats = [
            'd.m.Y H:i:s',
            'd.m.Y H:i',
            'd.m.Y',
            'd-m-Y H:i:s',
            'd-m-Y H:i',
            'd-m-Y',
            'd/m/Y H:i:s',
            'd/m/Y H:i',
            'd/m/Y',
            'Y-m-d H:i:s',
            'Y-m-d H:i',
            'Y-m-d',
            'YmdHis',
            'Ymd',
        ];

        foreach ($formats as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $trimmed);
            if ($dt instanceof DateTimeImmutable) {
                $errors = DateTimeImmutable::getLastErrors();
                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $dt->format('Y-m-d H:i:s');
                }
            }
        }

        try {
            $dt = new DateTimeImmutable($trimmed);
            return $dt->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return '';
        }
    }

    public static function transliterateAscii(string $v): string
    {
        $mapped = strtr($v, [
            'Ç' => 'C', 'ç' => 'c',
            'Ğ' => 'G', 'ğ' => 'g',
            'İ' => 'I', 'ı' => 'i',
            'Ö' => 'O', 'ö' => 'o',
            'Ş' => 'S', 'ş' => 's',
            'Ü' => 'U', 'ü' => 'u',
            'â' => 'a', 'Â' => 'A',
            'î' => 'i', 'Î' => 'I',
            'û' => 'u', 'Û' => 'U',
        ]);

        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $mapped);
            if (is_string($converted) && $converted !== '') {
                $mapped = $converted;
            }
        }

        $clean = (string) preg_replace('/[^\x20-\x7E]/', '', $mapped);

        return trim((string) preg_replace('/\s+/', ' ', $clean));
    }
}
