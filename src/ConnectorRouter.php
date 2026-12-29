<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector;

use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowAImaster\WebsiteConnector\Exceptions\ConnectorHttpException;

class ConnectorRouter
{
    /**
     * Emit an HTTP response returned by `dispatch()`.
     *
     * @param array{status:int, headers:array<string,string>, body:array<string,mixed>, rawBody?:string, isBinary?:bool} $res
     */
    public static function emitResponse(array $res): void
    {
        http_response_code($res['status']);
        foreach ($res['headers'] as $k => $v) {
            header("{$k}: {$v}");
        }
        if (!empty($res['isBinary']) && isset($res['rawBody'])) {
            echo $res['rawBody'];
            return;
        }
        echo json_encode($res['body'], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{status:int, headers:array<string,string>, body:array<string,mixed>, rawBody?:string, isBinary?:bool}
     */
    public static function dispatch(
        string $method,
        string $path,
        array $headers,
        string $rawBody,
        array $config
    ): array {
        $normMethod = strtoupper(trim($method));
        $baseHeaders = [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-GWA-Protocol-Version' => CanonicalSigner::PROTOCOL_VERSION,
            'X-GWA-SDK-Version' => CanonicalSigner::SDK_VERSION,
        ];

        /** @var NonceStoreInterface $nonceStore */
        $nonceStore = $config['nonceStore'];
        /** @var DatabaseAdapterInterface $adapter */
        $adapter = $config['adapter'];
        /** @var IdempotencyStoreInterface|null $idempStore */
        $idempStore = $config['idempotencyStore'] ?? ($adapter instanceof IdempotencyStoreInterface ? $adapter : null);

        $pathOnly = explode('?', $path, 2)[0];
        $normalized = $pathOnly !== '/' ? rtrim($pathOnly, '/') : '/';
        $subRoute = $normalized;
        foreach (['/api/growaimaster/v1', '/api/growwithai/v1'] as $prefix) {
            $pos = strpos($normalized, $prefix);
            if ($pos !== false) {
                $subRoute = substr($normalized, $pos + strlen($prefix));
                break;
            }
        }
        if ($subRoute === '') {
            $subRoute = '/';
        }

        $mediaServeDir = $config['mediaPublicServeDir']
            ?? (method_exists($adapter, 'getMediaOutputDir') ? $adapter->getMediaOutputDir() : null);

        if (
            $normMethod === 'GET'
            && is_string($mediaServeDir)
            && $mediaServeDir !== ''
            && preg_match('#^/media/([A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(png|jpe?g|webp))$#i', $subRoute, $mediaMatch)
        ) {
            $baseReal = realpath($mediaServeDir);
            $safeName = basename($mediaMatch[1]);
            $candidate = $baseReal !== false ? realpath($baseReal . DIRECTORY_SEPARATOR . $safeName) : false;
            if (
                $baseReal !== false
                && $candidate !== false
                && str_starts_with($candidate, $baseReal . DIRECTORY_SEPARATOR)
                && is_file($candidate)
            ) {
                $ext = strtolower($mediaMatch[2]);
                $mime = match ($ext) {
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    default => 'image/jpeg',
                };
                $bytes = (string) file_get_contents($candidate);
                return [
                    'status' => 200,
                    'headers' => [
                        'Content-Type' => $mime,
                        'Content-Length' => (string) strlen($bytes),
                        'Cache-Control' => 'public, max-age=31536000, immutable',
                        'X-Content-Type-Options' => 'nosniff',
                        'X-GWA-Protocol-Version' => CanonicalSigner::PROTOCOL_VERSION,
                        'X-GWA-SDK-Version' => CanonicalSigner::SDK_VERSION,
                    ],
                    'body' => ['ok' => true, 'binary' => true],
                    'rawBody' => $bytes,
                    'isBinary' => true,
                ];
            }
            return [
                'status' => 404,
                'headers' => $baseHeaders,
                'body' => ['ok' => false, 'error' => ['code' => 'MEDIA_NOT_FOUND', 'message' => 'Featured image file not found.']],
            ];
        }

        try {
            $auth = is_array($config['preverifiedAuth'] ?? null)
                ? $config['preverifiedAuth']
                : CanonicalSigner::verifyRequest(
                    $normMethod,
                    $path,
                    $headers,
                    $rawBody,
                    $config['credentials'],
                    $nonceStore,
                    (bool) ($config['requireHttps'] ?? true),
                    (bool) ($config['isHttps'] ?? true),
                    (bool) ($config['allowEphemeralNonceStore'] ?? false),
                    isset($config['nowSec']) ? (int) $config['nowSec'] : null
                );
        } catch (ConnectorHttpException $e) {
            if ($e->errorCode === 'CREDENTIALS_NOT_CONFIGURED') {
                return [
                    'status' => 503,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => false,
                        'status' => 'unconfigured',
                        'connector' => 'growaimaster-website-connector',
                        'connectorVersion' => CanonicalSigner::SDK_VERSION,
                        'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                        'authenticationReady' => false,
                        'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
                    ],
                ];
            }
            return [
                'status' => $e->statusCode,
                'headers' => $baseHeaders,
                'body' => ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]],
            ];
        }

        if ($normMethod === 'GET' && ($subRoute === '/health' || $subRoute === '/')) {
            $dbOk = $adapter->healthCheck();
            $storageMode = method_exists($adapter, 'getStorageMode') ? $adapter->getStorageMode() : ($config['storageMode'] ?? 'connector_fallback');
            $dbType = method_exists($adapter, 'getDatabaseType') ? $adapter->getDatabaseType() : 'unknown';
            $ormAdapter = method_exists($adapter, 'getOrmAdapter') ? $adapter->getOrmAdapter() : null;
            $caps = $adapter->capabilities();
            $caps['schemaDiscovery'] = method_exists($adapter, 'discoverSchema');
            $caps['nativeMapping'] = method_exists($adapter, 'validateMapping');
            return [
                'status' => $dbOk ? 200 : 503,
                'headers' => $baseHeaders,
                'body' => [
                    'ok' => $dbOk,
                    'status' => $dbOk ? 'healthy' : 'error',
                    'connector' => 'growaimaster-website-connector',
                    'connectorVersion' => CanonicalSigner::SDK_VERSION,
                    'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                    'schemaVersion' => CanonicalSigner::SCHEMA_VERSION,
                    'siteId' => $config['credentials']['siteId'],
                    'framework' => (string) ($config['framework'] ?? 'php'),
                    'authenticationReady' => true,
                    'databaseAdapterReady' => $dbOk,
                    'storageMode' => $storageMode,
                    'databaseType' => $dbType,
                    'ormAdapter' => $ormAdapter,
                    'capabilities' => $caps,
                    'timestamp' => gmdate('c'),
                ],
            ];
        }

        if ($normMethod === 'GET' && $subRoute === '/capabilities') {
            $caps = $adapter->capabilities();
            $caps['schemaDiscovery'] = method_exists($adapter, 'discoverSchema');
            $caps['nativeMapping'] = method_exists($adapter, 'validateMapping');
            return [
                'status' => 200,
                'headers' => $baseHeaders,
                'body' => [
                    'ok' => true,
                    'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                    'connectorVersion' => CanonicalSigner::SDK_VERSION,
                    'siteId' => $config['credentials']['siteId'],
                    'storageMode' => method_exists($adapter, 'getStorageMode') ? $adapter->getStorageMode() : ($config['storageMode'] ?? 'connector_fallback'),
                    'databaseType' => method_exists($adapter, 'getDatabaseType') ? $adapter->getDatabaseType() : 'unknown',
                    'ormAdapter' => method_exists($adapter, 'getOrmAdapter') ? $adapter->getOrmAdapter() : null,
                    'capabilities' => $caps,
                ],
            ];
        }

        if ($normMethod === 'GET' && ($subRoute === '/schema' || $subRoute === '/models')) {
            if (!method_exists($adapter, 'discoverSchema')) {
                return [
                    'status' => 200,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => true,
                        'storageMode' => 'connector_fallback',
                        'databaseType' => 'unknown',
                        'ormAdapter' => null,
                        'schemaVersionHash' => 'fallback_static',
                        'candidateModels' => [],
                        'recommendedModel' => null,
                        'suggestedMapping' => null,
                        'discoveredAt' => gmdate('c'),
                    ],
                ];
            }
            $schemaRes = $adapter->discoverSchema();
            if ($subRoute === '/models') {
                $modelsSummary = array_map(static fn(array $m): array => [
                    'name' => $m['name'],
                    'tableName' => $m['tableName'],
                    'confidenceScore' => $m['confidenceScore'],
                    'matchedSignals' => $m['matchedSignals'] ?? [],
                    'fieldCount' => count($m['fields'] ?? []),
                    'relationshipCount' => count($m['relationships'] ?? []),
                ], $schemaRes['candidateModels'] ?? []);
                return [
                    'status' => 200,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => true,
                        'storageMode' => $schemaRes['storageMode'] ?? 'native',
                        'databaseType' => $schemaRes['databaseType'] ?? 'unknown',
                        'ormAdapter' => $schemaRes['ormAdapter'] ?? null,
                        'schemaVersionHash' => $schemaRes['schemaVersionHash'] ?? '',
                        'recommendedModel' => $schemaRes['recommendedModel'] ?? null,
                        'models' => $modelsSummary,
                    ],
                ];
            }
            return ['status' => 200, 'headers' => $baseHeaders, 'body' => NativeSchemaMapper::formatHttpPayload($schemaRes)];
        }

        if ($normMethod === 'POST' && ($subRoute === '/mapping/validate' || $subRoute === '/mapping/preview')) {
            $reqJson = json_decode($rawBody !== '' ? $rawBody : '{}', true);
            if (!is_array($reqJson)) {
                return ['status' => 400, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'INVALID_JSON', 'message' => 'Request body must be valid JSON.']]];
            }
            $fn = ($subRoute === '/mapping/preview' && method_exists($adapter, 'previewMapping')) ? 'previewMapping' : 'validateMapping';
            if (!method_exists($adapter, $fn)) {
                return ['status' => 501, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'SCHEMA_DISCOVERY_NOT_SUPPORTED', 'message' => 'Adapter does not support native mapping validation.']]];
            }
            $report = $adapter->$fn($reqJson);
            return ['status' => !empty($report['valid']) ? 200 : 422, 'headers' => $baseHeaders, 'body' => NativeSchemaMapper::formatHttpPayload($report)];
        }

        if ($normMethod === 'POST' && $subRoute === '/cache/revalidate') {
            $reqJson = json_decode($rawBody !== '' ? $rawBody : '{}', true);
            if (is_callable($config['cacheRevalidator'] ?? null)) {
                $out = ($config['cacheRevalidator'])(is_array($reqJson) ? $reqJson : []);
                return ['status' => 200, 'headers' => $baseHeaders, 'body' => array_merge(['ok' => true], is_array($out) ? $out : [])];
            }
            return ['status' => 200, 'headers' => $baseHeaders, 'body' => ['ok' => true, 'revalidatedPaths' => [], 'revalidatedTags' => [], 'message' => 'Dynamic DB reads active; no cache layer purge required.']];
        }

        if (($normMethod === 'GET' || $normMethod === 'POST') && ($subRoute === '/sitemap' || $subRoute === '/sitemap/status')) {
            return ['status' => 200, 'headers' => $baseHeaders, 'body' => ['ok' => true, 'supported' => false, 'sitemapUrl' => rtrim((string) ($config['siteUrl'] ?? ''), '/') . '/sitemap.xml', 'lastUpdatedAt' => gmdate('c')]];
        }

        if ($normMethod === 'POST' && ($subRoute === '/articles' || $subRoute === '/test-draft')) {
            if (($config['storageMode'] ?? null) === 'native' && empty($config['allowConnectorFallback']) && !method_exists($adapter, 'discoverSchema')) {
                return ['status' => 409, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'NATIVE_SCHEMA_NOT_CONFIGURED', 'message' => 'Native storage mode requires a native database schema adapter.']]];
            }
            $payload = json_decode($rawBody !== '' ? $rawBody : '{}', true);
            if (!is_array($payload) || empty($payload['externalArticleId']) || empty($payload['title']) || empty($payload['contentHtml'])) {
                return [
                    'status' => 400,
                    'headers' => $baseHeaders,
                    'body' => ['ok' => false, 'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'externalArticleId, title, and contentHtml are required.']],
                ];
            }
            if ($subRoute === '/test-draft') {
                $payload['status'] = 'draft';
                $payload['isTestArticle'] = true;
            }
            $payload['status'] = in_array($payload['status'] ?? 'draft', ['draft', 'published', 'scheduled'], true)
                ? $payload['status']
                : 'draft';

            $idemKey = $auth['idempotencyKey'] !== '' ? $auth['idempotencyKey'] : "ext:{$payload['externalArticleId']}:{$payload['status']}";
            if ($idempStore) {
                $cached = $idempStore->getIdempotencyRecord($auth['siteId'], $idemKey);
                if ($cached) {
                    $cached['body']['deduplicated'] = true;
                    return ['status' => $cached['statusCode'], 'headers' => $baseHeaders, 'body' => $cached['body']];
                }
            }

            $existing = $adapter->findArticleByExternalId((string) $payload['externalArticleId']);
            if ($existing) {
                $body = [
                    'ok' => true,
                    'externalArticleId' => $existing['externalArticleId'],
                    'customerArticleId' => $existing['customerArticleId'],
                    'slug' => $existing['slug'],
                    'status' => $existing['status'],
                    'publishedUrl' => $existing['publishedUrl'],
                    'featuredImageUrl' => $existing['featuredImageUrl'],
                    'unsupportedFields' => [],
                    'updatedAt' => $existing['updatedAt'],
                    'deduplicated' => true,
                ];
                if ($idempStore) {
                    $idempStore->saveIdempotencyRecord($auth['siteId'], $idemKey, 200, $body);
                }
                return ['status' => 200, 'headers' => $baseHeaders, 'body' => $body];
            }

            try {
                $storedImageUrl = null;
                if (!empty($payload['featuredImage']['url'])) {
                    $dl = MediaDownloader::downloadSafe(
                        (string) $payload['featuredImage']['url'],
                        (bool) ($config['skipMediaFetchSsrfInTests'] ?? false),
                        $config['customMediaFetcher'] ?? null
                    );
                    $stored = $adapter->storeFeaturedImage([
                        'externalArticleId' => (string) $payload['externalArticleId'],
                        'slug' => HtmlSanitizer::sanitizeSlug((string) ($payload['slug'] ?? $payload['title'])),
                        'sourceUrl' => (string) $payload['featuredImage']['url'],
                        'bytes' => $dl['bytes'],
                        'mimeType' => $dl['mimeType'],
                        'filename' => HtmlSanitizer::sanitizeSlug((string) ($payload['slug'] ?? $payload['title'])) . '.' . $dl['extension'],
                        'altText' => (string) ($payload['featuredImage']['altText'] ?? ''),
                    ]);
                    $storedImageUrl = $stored['url'];
                }

                $payload['sanitizedHtml'] = HtmlSanitizer::sanitizeHtml((string) $payload['contentHtml']);
                $payload['storedFeaturedImageUrl'] = $storedImageUrl;
                $created = $adapter->createArticle($payload);
                $caps = $adapter->capabilities();
                $unsupported = [];
                if (empty($caps['seoMetadata']) && (!empty($payload['seoTitle']) || !empty($payload['seoDescription']))) {
                    $unsupported[] = 'seoMetadata';
                }
                if (empty($caps['categories']) && !empty($payload['categories'])) {
                    $unsupported[] = 'categories';
                }
                if (empty($caps['tags']) && !empty($payload['tags'])) {
                    $unsupported[] = 'tags';
                }
                $body = [
                    'ok' => true,
                    'externalArticleId' => $created['externalArticleId'],
                    'customerArticleId' => $created['customerArticleId'],
                    'slug' => $created['slug'],
                    'status' => $created['status'],
                    'publishedUrl' => $created['publishedUrl'],
                    'featuredImageUrl' => $created['featuredImageUrl'] ?? $storedImageUrl,
                    'unsupportedFields' => array_values(array_unique(array_merge($unsupported, $created['unsupportedFields'] ?? []))),
                    'updatedAt' => $created['updatedAt'],
                    'deduplicated' => false,
                ];
                if ($idempStore) {
                    $idempStore->saveIdempotencyRecord($auth['siteId'], $idemKey, 201, $body);
                }
                return ['status' => 201, 'headers' => $baseHeaders, 'body' => $body];
            } catch (ConnectorHttpException $e) {
                return ['status' => $e->statusCode, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]];
            }
        }

        if (preg_match('#^/articles/([^/]+)$#', $subRoute, $m)) {
            $extId = rawurldecode($m[1]);
            if ($normMethod === 'GET') {
                $record = $adapter->findArticleByExternalId($extId);
                if (!$record) {
                    return ['status' => 404, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'ARTICLE_NOT_FOUND', 'message' => 'Article not found.']]];
                }
                return [
                    'status' => 200,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => true,
                        'externalArticleId' => $record['externalArticleId'],
                        'customerArticleId' => $record['customerArticleId'],
                        'slug' => $record['slug'],
                        'status' => $record['status'],
                        'publishedUrl' => $record['publishedUrl'],
                        'featuredImageUrl' => $record['featuredImageUrl'],
                        'unsupportedFields' => [],
                        'updatedAt' => $record['updatedAt'],
                        'deduplicated' => false,
                    ],
                ];
            }

            if (in_array($normMethod, ['PATCH', 'PUT'], true)) {
                $patch = json_decode($rawBody !== '' ? $rawBody : '{}', true);
                if (!is_array($patch) || count($patch) === 0) {
                    return ['status' => 400, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Patch body required.']]];
                }
                if (!empty($patch['contentHtml'])) {
                    $patch['sanitizedHtml'] = HtmlSanitizer::sanitizeHtml((string) $patch['contentHtml']);
                }
                if (!empty($patch['featuredImage']['url'])) {
                    try {
                        $dl = MediaDownloader::downloadSafe(
                            (string) $patch['featuredImage']['url'],
                            (bool) ($config['skipMediaFetchSsrfInTests'] ?? false),
                            $config['customMediaFetcher'] ?? null
                        );
                        $stored = $adapter->storeFeaturedImage([
                            'externalArticleId' => $extId,
                            'slug' => HtmlSanitizer::sanitizeSlug((string) ($patch['slug'] ?? $extId)),
                            'sourceUrl' => (string) $patch['featuredImage']['url'],
                            'bytes' => $dl['bytes'],
                            'mimeType' => $dl['mimeType'],
                            'filename' => HtmlSanitizer::sanitizeSlug((string) ($patch['slug'] ?? $extId)) . '.' . $dl['extension'],
                            'altText' => (string) ($patch['featuredImage']['altText'] ?? ''),
                        ]);
                        $patch['storedFeaturedImageUrl'] = $stored['url'];
                    } catch (ConnectorHttpException $e) {
                        return ['status' => $e->statusCode, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]];
                    }
                }
                $updated = $adapter->updateArticle($extId, $patch);
                if (!$updated) {
                    return ['status' => 404, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'ARTICLE_NOT_FOUND', 'message' => 'Article not found.']]];
                }
                return [
                    'status' => 200,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => true,
                        'externalArticleId' => $updated['externalArticleId'],
                        'customerArticleId' => $updated['customerArticleId'],
                        'slug' => $updated['slug'],
                        'status' => $updated['status'],
                        'publishedUrl' => $updated['publishedUrl'],
                        'featuredImageUrl' => $updated['featuredImageUrl'],
                        'unsupportedFields' => [],
                        'updatedAt' => $updated['updatedAt'],
                        'deduplicated' => false,
                    ],
                ];
            }

            if ($normMethod === 'DELETE') {
                $canDelete = method_exists($adapter, 'deleteArticle')
                    && (!method_exists($adapter, 'supportsDelete') || $adapter->supportsDelete());
                if (!$canDelete) {
                    return [
                        'status' => 501,
                        'headers' => $baseHeaders,
                        'body' => ['ok' => false, 'error' => ['code' => 'NOT_SUPPORTED', 'message' => 'Article deletion is not implemented by this database adapter.']],
                    ];
                }
                $deleted = (bool) $adapter->deleteArticle($extId);
                if (!$deleted) {
                    return [
                        'status' => 404,
                        'headers' => $baseHeaders,
                        'body' => ['ok' => false, 'error' => ['code' => 'ARTICLE_NOT_FOUND', 'message' => 'Article not found.']],
                    ];
                }
                return [
                    'status' => 200,
                    'headers' => $baseHeaders,
                    'body' => [
                        'ok' => true,
                        'externalArticleId' => $extId,
                        'deleted' => true,
                    ],
                ];
            }
        }

        if (preg_match('#^/operations/([^/]+)$#', $subRoute, $opM)) {
            $opId = rawurldecode($opM[1]);
            return ['status' => 404, 'headers' => $baseHeaders, 'body' => ['ok' => false, 'error' => ['code' => 'OPERATION_NOT_FOUND', 'message' => "Async operation '{$opId}' not found."]]];
        }

        return [
            'status' => 404,
            'headers' => $baseHeaders,
            'body' => ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => "Unsupported route: {$normMethod} {$subRoute}"]],
        ];
    }
}
