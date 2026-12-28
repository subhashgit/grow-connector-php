<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector;

use GrowWithAI\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowWithAI\WebsiteConnector\Exceptions\ConnectorHttpException;

class CanonicalSigner
{
    public const PROTOCOL_VERSION = '1.0';
    public const SCHEMA_VERSION = '2026-01';
    public const SDK_VERSION = '1.0.0';
    public const MAX_SKEW_SECONDS = 300;
    public const NONCE_TTL_SECONDS = 600;
    public const MAX_BODY_BYTES = 2097152; // 2 MB

    public static function buildCanonicalString(
        string $method,
        string $path,
        int|string $timestamp,
        string $nonce,
        string $contentSha256,
        string $idempotencyKey = ''
    ): string {
        $normMethod = strtoupper(trim($method));
        $normPath = trim($path) !== '' ? trim($path) : '/';
        $normTs = trim((string) $timestamp);
        $normNonce = trim($nonce);
        $normSha = strtolower(trim($contentSha256));
        $normIdem = trim($idempotencyKey);

        return "{$normMethod}\n{$normPath}\n{$normTs}\n{$normNonce}\n{$normSha}\n{$normIdem}";
    }

    /**
     * @return array<string, string>
     */
    public static function signRequest(
        string $method,
        string $path,
        string $siteId,
        string $keyId,
        string $signingSecret,
        string $rawBody = '',
        string $idempotencyKey = '',
        ?int $timestampSec = null,
        ?string $nonce = null
    ): array {
        $ts = $timestampSec ?? time();
        $nonceVal = $nonce ?? bin2hex(random_bytes(16));
        $sha = hash('sha256', $rawBody);
        $canonical = self::buildCanonicalString($method, $path, $ts, $nonceVal, $sha, $idempotencyKey);
        $sig = 'v1=' . strtolower(hash_hmac('sha256', $canonical, $signingSecret));

        $headers = [
            'X-GWA-Site-ID' => $siteId,
            'X-GWA-Key-ID' => $keyId,
            'X-GWA-Timestamp' => (string) $ts,
            'X-GWA-Nonce' => $nonceVal,
            'X-GWA-Content-SHA256' => $sha,
            'X-GWA-Signature' => $sig,
        ];
        if ($idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        return $headers;
    }

    /**
     * @param array<string, string> $headers
     * @param array{
     *   siteId:string,
     *   keyId:string,
     *   signingSecret:string,
     *   secondaryKeyId?:?string,
     *   secondarySigningSecret?:?string,
     *   secondaryExpiresAt?:?string,
     *   revokedKeyIds?:array<int, string>,
     *   bearerToken?:?string
     * } $credentials
     * @return array{authMode:string, siteId:string, keyId:string, nonce:string, idempotencyKey:string}
     */
    public static function verifyRequest(
        string $method,
        string $path,
        array $headers,
        string $rawBody,
        array $credentials,
        NonceStoreInterface $nonceStore,
        bool $requireHttps = true,
        bool $isHttps = true,
        bool $allowEphemeralNonceStore = false,
        ?int $nowSec = null,
        int $maxSkewSeconds = self::MAX_SKEW_SECONDS,
        int $maxBodyBytes = self::MAX_BODY_BYTES
    ): array {
        if (strlen($rawBody) > $maxBodyBytes) {
            throw new ConnectorHttpException('PAYLOAD_TOO_LARGE', 'Request body exceeds limit.', 413);
        }

        $appEnv = strtolower((string) (getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? 'production')));
        if ($nonceStore->isEphemeral() && $appEnv === 'production' && !$allowEphemeralNonceStore) {
            throw new ConnectorHttpException(
                'NONCE_STORE_NOT_PERSISTENT',
                'In-memory nonce store is disallowed in production; configure PDO/DB/Redis NonceStore.',
                500
            );
        }

        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower((string) $k)] = trim((string) $v);
        }

        $proto = strtolower($norm['x-forwarded-proto'] ?? ($isHttps ? 'https' : 'http'));
        if ($requireHttps && $proto !== 'https') {
            throw new ConnectorHttpException('HTTPS_REQUIRED', 'GrowWithAI Connector requires HTTPS in production.', 403);
        }

        $sigHeader = $norm['x-gwa-signature'] ?? '';
        $authHeader = $norm['authorization'] ?? '';
        if ($sigHeader === '' && str_starts_with($authHeader, 'Bearer ') && !empty($credentials['bearerToken'])) {
            $token = trim(substr($authHeader, 7));
            if (!hash_equals((string) $credentials['bearerToken'], $token)) {
                throw new ConnectorHttpException('INVALID_BEARER_TOKEN', 'Invalid Bearer token.', 401);
            }
            $headerSite = $norm['x-gwa-site-id'] ?? '';
            if ($headerSite !== '' && !hash_equals($credentials['siteId'], $headerSite)) {
                throw new ConnectorHttpException('SITE_ID_MISMATCH', 'Site ID mismatch.', 401);
            }
            return [
                'authMode' => 'bearer',
                'siteId' => $credentials['siteId'],
                'keyId' => $credentials['keyId'],
                'nonce' => $norm['x-gwa-nonce'] ?? '',
                'idempotencyKey' => $norm['idempotency-key'] ?? '',
            ];
        }

        $siteId = $norm['x-gwa-site-id'] ?? '';
        $keyId = $norm['x-gwa-key-id'] ?? '';
        $tsRaw = $norm['x-gwa-timestamp'] ?? '';
        $nonce = $norm['x-gwa-nonce'] ?? '';
        $shaHeader = strtolower($norm['x-gwa-content-sha256'] ?? '');
        $idem = $norm['idempotency-key'] ?? '';

        if ($siteId === '' || !hash_equals($credentials['siteId'], $siteId)) {
            throw new ConnectorHttpException('INVALID_SITE_ID', 'Missing or invalid X-GWA-Site-ID header.', 401);
        }
        if ($keyId === '') {
            throw new ConnectorHttpException('MISSING_KEY_ID', 'Missing X-GWA-Key-ID header.', 401);
        }
        if (!ctype_digit($tsRaw)) {
            throw new ConnectorHttpException('INVALID_TIMESTAMP', 'Missing or invalid X-GWA-Timestamp header.', 401);
        }
        $ts = (int) $tsRaw;
        $now = $nowSec ?? time();
        if (abs($now - $ts) > $maxSkewSeconds) {
            throw new ConnectorHttpException('TIMESTAMP_EXPIRED', 'Timestamp expired.', 401);
        }
        if (strlen($nonce) < 8 || strlen($nonce) > 160) {
            throw new ConnectorHttpException('INVALID_NONCE', 'Missing or invalid X-GWA-Nonce header.', 401);
        }
        if (!preg_match('/^[a-f0-9]{64}$/', $shaHeader)) {
            throw new ConnectorHttpException('INVALID_CONTENT_HASH', 'Missing or malformed X-GWA-Content-SHA256.', 401);
        }

        $actualSha = hash('sha256', $rawBody);
        if (!hash_equals($actualSha, $shaHeader)) {
            throw new ConnectorHttpException('BODY_HASH_MISMATCH', 'X-GWA-Content-SHA256 mismatch.', 401);
        }

        $providedHex = strtolower((string) preg_replace('/^v1=/i', '', $sigHeader));
        if (!preg_match('/^[a-f0-9]{64}$/', $providedHex)) {
            throw new ConnectorHttpException('MISSING_SIGNATURE', 'Missing or malformed X-GWA-Signature.', 401);
        }

        $revoked = $credentials['revokedKeyIds'] ?? [];
        if (in_array($keyId, $revoked, true)) {
            throw new ConnectorHttpException('KEY_REVOKED', 'Key has been revoked.', 401);
        }

        $secret = null;
        if ($keyId === $credentials['keyId'] && !empty($credentials['signingSecret'])) {
            $secret = $credentials['signingSecret'];
        } elseif (!empty($credentials['secondaryKeyId']) && $keyId === $credentials['secondaryKeyId'] && !empty($credentials['secondarySigningSecret'])) {
            if (!empty($credentials['secondaryExpiresAt'])) {
                $expTs = strtotime((string) $credentials['secondaryExpiresAt']);
                if ($expTs === false || $expTs <= $now) {
                    throw new ConnectorHttpException('ROTATED_KEY_EXPIRED', 'Rotated key grace period expired.', 401);
                }
            }
            $secret = $credentials['secondarySigningSecret'];
        }
        if ($secret === null) {
            throw new ConnectorHttpException('UNKNOWN_KEY_ID', 'Unknown key identifier.', 401);
        }

        $canonical = self::buildCanonicalString($method, $path, $ts, $nonce, $actualSha, $idem);
        $expectedHex = strtolower(hash_hmac('sha256', $canonical, $secret));
        if (!hash_equals($expectedHex, $providedHex)) {
            throw new ConnectorHttpException('INVALID_SIGNATURE', 'HMAC signature mismatch.', 401);
        }

        if (!$nonceStore->reserveNonce($siteId, $nonce, $ts, self::NONCE_TTL_SECONDS, $now)) {
            throw new ConnectorHttpException('NONCE_REPLAYED', 'Nonce has already been consumed.', 409);
        }

        return [
            'authMode' => 'hmac_v1',
            'siteId' => $siteId,
            'keyId' => $keyId,
            'nonce' => $nonce,
            'idempotencyKey' => $idem,
        ];
    }
}
