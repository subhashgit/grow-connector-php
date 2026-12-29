<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector;

use GrowAImaster\WebsiteConnector\Exceptions\ConnectorHttpException;

class MediaDownloader
{
    public const MAX_BYTES = 10485760; // 10 MB

    /** @var array<int, string> */
    private const ALLOWED_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'];

    public static function assertSafePublicUrl(string $rawUrl): string
    {
        $parts = parse_url($rawUrl);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            throw new ConnectorHttpException('INVALID_MEDIA_URL', 'Invalid featured image URL.', 400);
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new ConnectorHttpException('UNSAFE_MEDIA_PROTOCOL', 'Featured image URL must use HTTP or HTTPS.', 400);
        }
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
            throw new ConnectorHttpException('SSRF_BLOCKED', 'Local image hostnames are blocked.', 400);
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicIp($host)) {
                throw new ConnectorHttpException('SSRF_BLOCKED', 'Private/metadata IPs are blocked for featured images.', 400);
            }
            return $rawUrl;
        }
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (!is_array($records) || count($records) === 0) {
            throw new ConnectorHttpException('DNS_RESOLUTION_FAILED', 'Could not resolve featured image hostname.', 400);
        }
        foreach ($records as $r) {
            $ip = $r['ip'] ?? $r['ipv6'] ?? null;
            if (is_string($ip) && !self::isPublicIp($ip)) {
                throw new ConnectorHttpException('SSRF_BLOCKED', 'Featured image host resolved to non-public IP.', 400);
            }
        }
        return $rawUrl;
    }

    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    public static function detectImageMime(string $bytes): ?string
    {
        if (strlen($bytes) < 12) {
            return null;
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if (substr($bytes, 0, 3) === "\xff\xd8\xff") {
            return 'image/jpeg';
        }
        if (substr($bytes, 0, 6) === 'GIF87a' || substr($bytes, 0, 6) === 'GIF89a') {
            return 'image/gif';
        }
        if (substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (substr($bytes, 4, 4) === 'ftyp') {
            return 'image/avif';
        }
        return null;
    }

    /**
     * @param callable(string):array{bytes:string, mimeType:string}|null $customFetcher
     * @return array{bytes:string, mimeType:string, extension:string}
     */
    public static function downloadSafe(
        string $url,
        bool $skipSsrfInTests = false,
        ?callable $customFetcher = null,
        int $maxBytes = self::MAX_BYTES
    ): array {
        if ($customFetcher !== null) {
            $res = $customFetcher($url);
            $bytes = $res['bytes'];
            if (strlen($bytes) === 0 || strlen($bytes) > $maxBytes) {
                throw new ConnectorHttpException('IMAGE_SIZE_INVALID', 'Image size out of bounds.', 400);
            }
            $mime = self::detectImageMime($bytes) ?? $res['mimeType'];
            if (!in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
                throw new ConnectorHttpException('INVALID_IMAGE_TYPE', 'Unsupported image mime type.', 400);
            }
            $ext = str_replace('jpeg', 'jpg', explode('/', $mime)[1] ?? 'png');
            return ['bytes' => $bytes, 'mimeType' => $mime, 'extension' => $ext];
        }

        $currentUrl = $url;
        $bytes = '';
        $status = 0;
        for ($hop = 0; $hop <= 3; $hop++) {
            if (!$skipSsrfInTests) {
                self::assertSafePublicUrl($currentUrl);
            }
            $ch = curl_init($currentUrl);
            if ($ch === false) {
                throw new ConnectorHttpException('IMAGE_DOWNLOAD_FAILED', 'Unable to initialize cURL.', 502);
            }
            $redirectLocation = '';
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_MAXFILESIZE => $maxBytes,
                CURLOPT_HTTPHEADER => ['Accept: image/*'],
                CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$redirectLocation): int {
                    if (stripos($headerLine, 'Location:') === 0) {
                        $redirectLocation = trim(substr($headerLine, 9));
                    }
                    return strlen($headerLine);
                },
            ]);
            $resBytes = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($status >= 300 && $status < 400 && $redirectLocation !== '') {
                if ($hop >= 3) {
                    throw new ConnectorHttpException('IMAGE_DOWNLOAD_FAILED', 'Too many featured image redirects.', 502);
                }
                if (str_starts_with($redirectLocation, '/')) {
                    $p = parse_url($currentUrl);
                    $currentUrl = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . $redirectLocation;
                } else {
                    $currentUrl = $redirectLocation;
                }
                continue;
            }
            $bytes = is_string($resBytes) ? $resBytes : '';
            break;
        }

        if ($bytes === '' || $status < 200 || $status >= 300 || strlen($bytes) > $maxBytes) {
            throw new ConnectorHttpException('IMAGE_DOWNLOAD_FAILED', "Failed to download featured image (HTTP {$status}).", 502);
        }

        $mime = self::detectImageMime($bytes);
        if ($mime === null || !in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw new ConnectorHttpException('INVALID_IMAGE_BYTES', 'Invalid image binary signature.', 400);
        }
        $ext = str_replace('jpeg', 'jpg', explode('/', $mime)[1] ?? 'png');
        return ['bytes' => $bytes, 'mimeType' => $mime, 'extension' => $ext];
    }
}
