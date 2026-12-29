<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector;

use GrowAImaster\WebsiteConnector\Adapters\PdoConnectorStore;

/**
 * Zero-boilerplate entrypoint for GrowAImaster Protocol v1 PHP integrations.
 */
final class GrowAImasterConnector
{
    /** @var array<string, PdoConnectorStore> */
    private static array $stores = [];

    /** @var array<string, bool> */
    private static array $loadedEnvFiles = [];

    public static function loadDotEnv(?string $baseDir = null): void
    {
        $candidates = [];
        if ($baseDir !== null && $baseDir !== '') {
            $candidates[] = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.env';
        }
        $cwd = getcwd();
        if (is_string($cwd) && $cwd !== '') {
            $candidates[] = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.env';
            $candidates[] = dirname($cwd) . DIRECTORY_SEPARATOR . '.env';
        }
        if (!empty($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) {
            $scriptDir = dirname($_SERVER['SCRIPT_FILENAME']);
            $candidates[] = $scriptDir . DIRECTORY_SEPARATOR . '.env';
            $candidates[] = dirname($scriptDir) . DIRECTORY_SEPARATOR . '.env';
        }

        foreach (array_unique($candidates) as $envFile) {
            if (isset(self::$loadedEnvFiles[$envFile]) || !is_file($envFile) || !is_readable($envFile)) {
                continue;
            }
            self::$loadedEnvFiles[$envFile] = true;
            $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                    continue;
                }
                if (str_starts_with($trimmed, 'export ')) {
                    $trimmed = trim(substr($trimmed, 7));
                }
                $eqPos = strpos($trimmed, '=');
                if ($eqPos === false || $eqPos === 0) {
                    continue;
                }
                $key = trim(substr($trimmed, 0, $eqPos));
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
                    continue;
                }
                if (getenv($key) !== false || array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER)) {
                    continue;
                }
                $rawVal = trim(substr($trimmed, $eqPos + 1));
                $len = strlen($rawVal);
                if ($len >= 2 && (($rawVal[0] === '"' && $rawVal[$len - 1] === '"') || ($rawVal[0] === "'" && $rawVal[$len - 1] === "'"))) {
                    $rawVal = substr($rawVal, 1, -1);
                }
                $_ENV[$key] = $rawVal;
                $_SERVER[$key] = $rawVal;
                @putenv("{$key}={$rawVal}");
            }
        }
    }

    /** @param array<string, mixed>|null $server */
    public static function detectSiteUrl(?array $server = null, ?string $siteUrl = null): string
    {
        if ($siteUrl !== null && trim($siteUrl) !== '') {
            return rtrim(trim($siteUrl), '/');
        }
        foreach (['SITE_URL', 'APP_URL', 'PUBLIC_SITE_URL'] as $var) {
            $val = self::readEnv($var);
            if ($val !== '') {
                return rtrim($val, '/');
            }
        }
        $srv = $server ?? $_SERVER;
        $proto = (!empty($srv['HTTP_X_FORWARDED_PROTO']) && is_string($srv['HTTP_X_FORWARDED_PROTO']))
            ? trim(explode(',', $srv['HTTP_X_FORWARDED_PROTO'])[0])
            : ((!empty($srv['HTTPS']) && $srv['HTTPS'] !== 'off') ? 'https' : 'http');
        $host = '';
        if (!empty($srv['HTTP_X_FORWARDED_HOST']) && is_string($srv['HTTP_X_FORWARDED_HOST'])) {
            $host = trim(explode(',', $srv['HTTP_X_FORWARDED_HOST'])[0]);
        } elseif (!empty($srv['HTTP_HOST']) && is_string($srv['HTTP_HOST'])) {
            $host = trim($srv['HTTP_HOST']);
        }
        if ($host !== '') {
            return "{$proto}://{$host}";
        }
        return 'http://localhost';
    }

    /** @param array<string, mixed> $options */
    public static function getDefaultStore(?string $siteUrl = null, array $options = []): PdoConnectorStore
    {
        self::loadDotEnv($options['envDir'] ?? null);
        $resolvedSiteUrl = self::detectSiteUrl(
            is_array($options['server'] ?? null) ? $options['server'] : null,
            $siteUrl
        );
        $blogBase = self::readDualEnv('GROWAIMASTER_BLOG_BASE_PATH', 'GROWWITHAI_BLOG_BASE_PATH') ?: '/blog';
        $dsn = (string) ($options['dsn'] ?? (self::readDualEnv('GROWAIMASTER_DATABASE_URL', 'GROWWITHAI_DATABASE_URL') ?: self::readEnv('DB_DSN')));
        $dbPath = (string) ($options['dbPath'] ?? (
            self::readDualEnv('GROWAIMASTER_SQLITE_PATH', 'GROWWITHAI_SQLITE_PATH')
            ?: self::readEnv('GWA_SQLITE_PATH')
        ));
        if ($dbPath === '' && $dsn === '') {
            $base = !empty($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])
                ? dirname($_SERVER['SCRIPT_FILENAME'])
                : (getcwd() ?: sys_get_temp_dir());
            $primaryDir = rtrim($base, DIRECTORY_SEPARATOR) . '/.data/growaimaster';
            $legacyDir = rtrim($base, DIRECTORY_SEPARATOR) . '/.data/growwithai';
            $dataDir = (!is_dir($primaryDir) && is_file($legacyDir . '/connector.sqlite')) ? $legacyDir : $primaryDir;
            $dbPath = $dataDir . '/connector.sqlite';
        }
        $mediaDir = (string) ($options['mediaDir'] ?? self::readDualEnv('GROWAIMASTER_MEDIA_DIR', 'GROWWITHAI_MEDIA_DIR'));
        if ($mediaDir === '') {
            $mediaBase = $dbPath !== '' && $dbPath !== ':memory:' ? dirname($dbPath) : (getcwd() ?: sys_get_temp_dir()) . '/.data/growaimaster';
            $mediaDir = rtrim($mediaBase, DIRECTORY_SEPARATOR) . '/media';
        }
        $mediaPrefix = (string) ($options['mediaPublicPrefix'] ?? (self::readDualEnv('GROWAIMASTER_MEDIA_PUBLIC_PREFIX', 'GROWWITHAI_MEDIA_PUBLIC_PREFIX') ?: '/api/growaimaster/v1/media'));

        if ($dsn === '' && $dbPath !== '' && $dbPath !== ':memory:') {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
        }

        $pdo = $options['pdo'] ?? null;
        if (!$pdo instanceof \PDO) {
            if ($dsn !== '') {
                $pdo = new \PDO(
                    $dsn,
                    self::readDualEnv('GROWAIMASTER_DB_USER', 'GROWWITHAI_DB_USER') ?: null,
                    self::readDualEnv('GROWAIMASTER_DB_PASS', 'GROWWITHAI_DB_PASS') ?: null
                );
            } else {
                $cacheKey = realpath(dirname($dbPath)) . '/' . basename($dbPath) . "|{$resolvedSiteUrl}|{$blogBase}|{$mediaDir}|{$mediaPrefix}";
                if (isset(self::$stores[$cacheKey])) {
                    return self::$stores[$cacheKey];
                }
                $pdo = new \PDO("sqlite:{$dbPath}");
                $store = new PdoConnectorStore($pdo, $resolvedSiteUrl, $blogBase, $mediaDir, $mediaPrefix);
                self::$stores[$cacheKey] = $store;
                return $store;
            }
        }

        return new PdoConnectorStore($pdo, $resolvedSiteUrl, $blogBase, $mediaDir, $mediaPrefix);
    }

    /**
     * Dispatch the current PHP HTTP request using `GROWAIMASTER_*` (or `GROWWITHAI_*`) env vars and zero-config SQLite/PDO store.
     *
     * @param array<string, mixed> $options
     * @return array{status:int, headers:array<string,string>, body:array<string,mixed>, rawBody?:string, isBinary?:bool}
     */
    public static function dispatchFromGlobals(array $options = []): array
    {
        self::loadDotEnv($options['envDir'] ?? null);
        $server = is_array($options['server'] ?? null) ? $options['server'] : $_SERVER;
        $method = strtoupper((string) ($options['method'] ?? ($server['REQUEST_METHOD'] ?? 'GET')));
        $requestUri = (string) ($options['requestUri'] ?? ($server['REQUEST_URI'] ?? '/api/growaimaster/v1/health'));

        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        if ($headers === []) {
            foreach ($server as $key => $val) {
                if (!is_string($val) || !is_string($key)) {
                    continue;
                }
                if (str_starts_with($key, 'HTTP_')) {
                    $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $val;
                } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                    $headers[strtolower(str_replace('_', '-', $key))] = $val;
                }
            }
        }

        $rawBody = array_key_exists('rawBody', $options)
            ? (string) $options['rawBody']
            : (in_array($method, ['GET', 'HEAD'], true) ? '' : ((string) @file_get_contents('php://input')));

        $isHttps = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off')
            || (strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

        $envRequireHttps = self::readDualEnv('GROWAIMASTER_REQUIRE_HTTPS', 'GWA_REQUIRE_HTTPS');
        $appEnv = strtolower(self::readEnv('APP_ENV') ?: 'production');
        $requireHttps = array_key_exists('requireHttps', $options)
            ? (bool) $options['requireHttps']
            : ($envRequireHttps !== '' ? $envRequireHttps !== 'false' : $appEnv === 'production');

        $store = $options['adapter'] ?? self::getDefaultStore(
            is_string($options['siteUrl'] ?? null) ? $options['siteUrl'] : null,
            $options
        );
        $credentials = $options['credentials'] ?? CanonicalSigner::credentialsFromEnv(
            is_array($options['env'] ?? null) ? $options['env'] : null
        );

        return ConnectorRouter::dispatch($method, $requestUri, $headers, $rawBody, [
            'credentials' => $credentials,
            'adapter' => $store,
            'nonceStore' => $options['nonceStore'] ?? $store,
            'idempotencyStore' => $options['idempotencyStore'] ?? $store,
            'framework' => (string) ($options['framework'] ?? 'php'),
            'requireHttps' => $requireHttps,
            'isHttps' => $isHttps,
            'allowEphemeralNonceStore' => false,
            'skipMediaFetchSsrfInTests' => (bool) ($options['skipMediaFetchSsrfInTests'] ?? (self::readDualEnv('GROWAIMASTER_ALLOW_LOCAL_MEDIA_FETCH', 'GWA_ALLOW_LOCAL_MEDIA_FETCH') === 'true')),
            'customMediaFetcher' => $options['customMediaFetcher'] ?? null,
            'mediaPublicServeDir' => $options['mediaPublicServeDir']
                ?? (method_exists($store, 'getMediaOutputDir') ? $store->getMediaOutputDir() : null),
            'nowSec' => $options['nowSec'] ?? null,
        ]);
    }

    /**
     * One-line PHP endpoint handler: dispatches `/api/growaimaster/v1/*` and `/api/growwithai/v1/*`.
     *
     * @param array<string, mixed> $options
     */
    public static function handleFromEnv(array $options = []): void
    {
        $res = self::dispatchFromGlobals($options);
        ConnectorRouter::emitResponse($res);
    }

    /** @return array<int, array<string, mixed>> */
    public static function listPublishedArticles(?string $siteUrl = null, array $options = []): array
    {
        return self::getDefaultStore($siteUrl, $options)->listPublicArticles();
    }

    /** @return array<string, mixed>|null */
    public static function getPublishedArticleBySlug(string $slug, ?string $siteUrl = null, array $options = []): ?array
    {
        return self::getDefaultStore($siteUrl, $options)->getPublicArticleBySlug($slug);
    }

    /**
     * Secret-safe environment diagnostic report (never includes signing secrets).
     *
     * @param array<string, mixed>|null $env
     * @return array<string, mixed>
     */
    public static function doctor(?array $env = null): array
    {
        if ($env === null) {
            self::loadDotEnv();
        }
        $creds = CanonicalSigner::credentialsFromEnv($env);
        $siteId = $creds['siteId'];
        $keyId = $creds['keyId'];
        $secretConfigured = $creds['signingSecret'] !== '';

        return [
            'ok' => $siteId !== '' && $keyId !== '' && $secretConfigured,
            'sdk' => 'growaimaster/website-connector',
            'sdkVersion' => CanonicalSigner::SDK_VERSION,
            'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
            'siteIdConfigured' => $siteId !== '',
            'siteIdPreview' => $siteId !== '' ? (substr($siteId, 0, 8) . '...') : null,
            'keyIdConfigured' => $keyId !== '',
            'keyIdPreview' => $keyId !== '' ? (substr($keyId, 0, 8) . '...') : null,
            'signingSecretConfigured' => $secretConfigured,
            'secondaryKeyConfigured' => !empty($creds['secondaryKeyId']) && !empty($creds['secondarySigningSecret']),
            'phpVersion' => PHP_VERSION,
            'pdoDrivers' => class_exists(\PDO::class) ? \PDO::getAvailableDrivers() : [],
        ];
    }

    private static function readEnv(string $key): string
    {
        if (array_key_exists($key, $_ENV) && $_ENV[$key] !== null) {
            return trim((string) $_ENV[$key]);
        }
        if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== null) {
            return trim((string) $_SERVER[$key]);
        }
        $v = getenv($key);
        return is_string($v) ? trim($v) : '';
    }

    private static function readDualEnv(string $primary, string $legacy): string
    {
        $val = self::readEnv($primary);
        return $val !== '' ? $val : self::readEnv($legacy);
    }
}
