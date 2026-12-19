<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Support;

final class HttpClient
{
    /** @var callable|null */
    private $transport;

    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport;
    }

    /**
     * Execute an HTTP request and return status, lowercased headers, and raw body.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        int $timeout = 25,
    ): array {
        $upperMethod = strtoupper(trim($method));

        if ($this->transport !== null) {
            /** @var array{status?: int, headers?: array<string, string>, body?: string} $result */
            $result = ($this->transport)($upperMethod, $url, $headers, $body, $timeout);
            $normalizedHeaders = [];
            foreach (($result['headers'] ?? []) as $k => $v) {
                $normalizedHeaders[strtolower((string) $k)] = (string) $v;
            }

            return [
                'status'  => (int) ($result['status'] ?? 200),
                'headers' => $normalizedHeaders,
                'body'    => (string) ($result['body'] ?? ''),
            ];
        }

        if (!self::isPublicHttpUrl($url)) {
            throw new CarrierException(
                'Güvenlik ihlali: Yalnızca herkese açık HTTP/HTTPS adreslerine istek gönderilebilir.',
                '',
                null,
                null,
                self::redactPayload($body),
            );
        }

        if (!function_exists('curl_init')) {
            throw new CarrierException('Sunucuda PHP cURL eklentisi etkin değil.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new CarrierException('cURL oturumu başlatılamadı.');
        }

        $responseHeaders = [];
        $curlHeaders = [];
        foreach ($headers as $name => $value) {
            $curlHeaders[] = "{$name}: {$value}";
        }

        $safeTimeout = max(3, min(120, $timeout));

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $upperMethod,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => $safeTimeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $safeTimeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => $curlHeaders,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
        ]);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $rawBody = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErrno !== 0 || $rawBody === false) {
            throw new CarrierException(
                'HTTP bağlantı hatası: ' . ($curlError !== '' ? $curlError : "cURL #{$curlErrno}"),
                '',
                $httpStatus > 0 ? $httpStatus : null,
                null,
                self::redactPayload($body),
            );
        }

        return [
            'status'  => $httpStatus,
            'headers' => $responseHeaders,
            'body'    => (string) $rawBody,
        ];
    }

    /**
     * Execute a JSON HTTP request and decode the JSON response if present.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $payload
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public function requestJson(
        string $method,
        string $url,
        array $headers = [],
        ?array $payload = null,
        int $timeout = 25,
    ): array {
        $hasAccept = false;
        $hasContentType = false;
        foreach ($headers as $k => $_v) {
            $lk = strtolower($k);
            if ($lk === 'accept') {
                $hasAccept = true;
            }
            if ($lk === 'content-type') {
                $hasContentType = true;
            }
        }

        if (!$hasAccept) {
            $headers['Accept'] = 'application/json';
        }
        if (!$hasContentType && $payload !== null) {
            $headers['Content-Type'] = 'application/json; charset=utf-8';
        }

        $body = null;
        if ($payload !== null) {
            $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new CarrierException('JSON istek gövdesi oluşturulamadı.');
            }
            $body = $encoded;
        }

        $response = $this->request($method, $url, $headers, $body, $timeout);
        $decoded = null;
        $trimmed = trim($response['body']);
        if ($trimmed !== '') {
            $parsed = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $decoded = $parsed;
            }
        }

        return [
            'status'  => $response['status'],
            'headers' => $response['headers'],
            'body'    => $response['body'],
            'json'    => $decoded,
        ];
    }

    /**
     * Redact secrets, passwords, and tokens from logged payloads (JSON, XML, headers, query strings).
     */
    public static function redactPayload(?string $payload): ?string
    {
        if ($payload === null || $payload === '') {
            return $payload;
        }

        $secretKeys = 'Authorization|X-IBM-Client-Secret|X-Auth-Token|password|clientSecret|client_secret|wsPassword|ws_password|query_password|Password|Sifre|pSifre|WebPassword|jwt|token|accessToken|access_token|refreshToken|refresh_token';

        // JSON string values: "password": "secret"
        $redacted = (string) preg_replace(
            '/("(?:' . $secretKeys . ')"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i',
            '$1"[REDACTED]"',
            $payload
        );

        // XML tags: <ns:Password>secret</ns:Password> or <Sifre>secret</Sifre>
        $redacted = (string) preg_replace(
            '/(<(?:[a-zA-Z0-9_-]+:)?(?:' . $secretKeys . ')\b[^>]*>)(.*?)(<\/(?:[a-zA-Z0-9_-]+:)?(?:' . $secretKeys . ')>)/is',
            '$1[REDACTED]$3',
            $redacted
        );

        // Header-style lines: Authorization: Bearer xyz
        $redacted = (string) preg_replace(
            '/^((?:Authorization|X-IBM-Client-Secret|X-Auth-Token)\s*:\s*).*$/im',
            '$1[REDACTED]',
            $redacted
        );

        // Query string parameters: password=abc&...
        $redacted = (string) preg_replace(
            '/((?:^|[?&])(?:' . $secretKeys . ')=)[^&\s]*/i',
            '$1[REDACTED]',
            $redacted
        );

        return $redacted;
    }

    /**
     * Validate that a URL is public HTTP/HTTPS and does not target private or reserved IP ranges (SSRF guard).
     */
    private static function isPublicHttpUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        $records = gethostbynamel($host);
        if (!is_array($records) || $records === []) {
            return false;
        }

        foreach ($records as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return true;
    }
}
