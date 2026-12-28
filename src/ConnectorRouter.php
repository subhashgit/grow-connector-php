<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector;

use GrowWithAI\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowWithAI\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowWithAI\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowWithAI\WebsiteConnector\Exceptions\ConnectorHttpException;

class ConnectorRouter
{
    /**
     * @param array<string, mixed> $config
     * @return array{status:int, headers:array<string,string>, body:array<string,mixed>}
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

        try {
            $auth = CanonicalSigner::verifyRequest(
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
            return [
                'status' => $e->statusCode,
                'headers' => $baseHeaders,
                'body' => ['ok' => false, 'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]],
            ];
        }

        $pathOnly = explode('?', $path, 2)[0];
        $normalized = $pathOnly !== '/' ? rtrim($pathOnly, '/') : '/';
        $pos = strpos($normalized, '/api/growwithai/v1');
        $subRoute = $pos !== false ? substr($normalized, $pos + strlen('/api/growwithai/v1')) : $normalized;
        if ($subRoute === '') {
            $subRoute = '/';
        }

        if ($normMethod === 'GET' && ($subRoute === '/health' || $subRoute === '/')) {
            $dbOk = $adapter->healthCheck();
            return [
                'status' => $dbOk ? 200 : 503,
                'headers' => $baseHeaders,
                'body' => [
                    'ok' => $dbOk,
                    'status' => $dbOk ? 'healthy' : 'error',
                    'connector' => 'growwithai-website-connector',
                    'connectorVersion' => CanonicalSigner::SDK_VERSION,
                    'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                    'schemaVersion' => CanonicalSigner::SCHEMA_VERSION,
                    'siteId' => $config['credentials']['siteId'],
                    'framework' => (string) ($config['framework'] ?? 'php'),
                    'authenticationReady' => true,
                    'databaseAdapterReady' => $dbOk,
                    'capabilities' => $adapter->capabilities(),
                    'timestamp' => gmdate('c'),
                ],
            ];
        }

        if ($normMethod === 'GET' && $subRoute === '/capabilities') {
            return [
                'status' => 200,
                'headers' => $baseHeaders,
                'body' => [
                    'ok' => true,
                    'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                    'connectorVersion' => CanonicalSigner::SDK_VERSION,
                    'siteId' => $config['credentials']['siteId'],
                    'capabilities' => $adapter->capabilities(),
                ],
            ];
        }

        if ($normMethod === 'POST' && ($subRoute === '/articles' || $subRoute === '/test-draft')) {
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
                $body = [
                    'ok' => true,
                    'externalArticleId' => $created['externalArticleId'],
                    'customerArticleId' => $created['customerArticleId'],
                    'slug' => $created['slug'],
                    'status' => $created['status'],
                    'publishedUrl' => $created['publishedUrl'],
                    'featuredImageUrl' => $created['featuredImageUrl'] ?? $storedImageUrl,
                    'unsupportedFields' => [],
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

            if ($normMethod === 'PATCH') {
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
        }

        return [
            'status' => 404,
            'headers' => $baseHeaders,
            'body' => ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => "Unsupported route: {$normMethod} {$subRoute}"]],
        ];
    }
}
