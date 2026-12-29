<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Adapters;

use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowAImaster\WebsiteConnector\HtmlSanitizer;

class PdoConnectorStore implements DatabaseAdapterInterface, NonceStoreInterface, IdempotencyStoreInterface
{
    private \PDO $pdo;
    private string $siteUrl;
    private string $blogBasePath;
    private ?string $mediaOutputDir;
    private string $mediaPublicPrefix;

    public function __construct(
        \PDO $pdo,
        string $siteUrl,
        string $blogBasePath = '/blog',
        ?string $mediaOutputDir = null,
        string $mediaPublicPrefix = '/uploads/gwa'
    ) {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->siteUrl = rtrim($siteUrl, '/');
        $this->blogBasePath = '/' . trim($blogBasePath, '/');
        $this->mediaOutputDir = $mediaOutputDir;
        $this->mediaPublicPrefix = '/' . trim($mediaPublicPrefix, '/');
        if ($this->mediaOutputDir && !is_dir($this->mediaOutputDir)) {
            mkdir($this->mediaOutputDir, 0775, true);
        }
        $this->migrate();
    }

    public function getMediaOutputDir(): ?string
    {
        return $this->mediaOutputDir;
    }

    public function isEphemeral(): bool
    {
        return false;
    }

    public function migrate(): void
    {
        $driver = strtolower((string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $longText = $driver === 'mysql' ? 'LONGTEXT' : 'TEXT';

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS gwa_articles (
                customer_article_id VARCHAR(64) PRIMARY KEY,
                external_article_id VARCHAR(191) NOT NULL UNIQUE,
                slug VARCHAR(255) NOT NULL,
                title TEXT NOT NULL,
                excerpt TEXT NOT NULL,
                content_html {$longText} NOT NULL,
                content_markdown {$longText} NOT NULL,
                seo_title TEXT NOT NULL,
                seo_description TEXT NOT NULL,
                canonical_url TEXT,
                featured_image_url TEXT,
                featured_image_alt_text TEXT,
                categories_json TEXT NOT NULL,
                tags_json TEXT NOT NULL,
                author_name VARCHAR(255),
                status VARCHAR(32) NOT NULL DEFAULT 'draft',
                published_url TEXT,
                published_at VARCHAR(64),
                scheduled_for VARCHAR(64),
                language VARCHAR(16) NOT NULL DEFAULT 'en',
                is_test_article INTEGER NOT NULL DEFAULT 0,
                updated_at VARCHAR(64) NOT NULL,
                created_at VARCHAR(64) NOT NULL
            )
        ");
        $this->pdo->exec('
            CREATE TABLE IF NOT EXISTS gwa_nonces (
                site_id VARCHAR(120) NOT NULL,
                nonce VARCHAR(160) NOT NULL,
                expires_at BIGINT NOT NULL,
                created_at BIGINT NOT NULL,
                PRIMARY KEY (site_id, nonce)
            )
        ');
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS gwa_idempotency (
                site_id VARCHAR(120) NOT NULL,
                idempotency_key VARCHAR(191) NOT NULL,
                status_code INTEGER NOT NULL,
                response_json {$longText} NOT NULL,
                created_at VARCHAR(64) NOT NULL,
                PRIMARY KEY (site_id, idempotency_key)
            )
        ");
    }

    public function healthCheck(): bool
    {
        $stmt = $this->pdo->query('SELECT 1');
        return $stmt !== false;
    }

    public function capabilities(): array
    {
        return [
            'createArticle' => true,
            'updateArticle' => true,
            'drafts' => true,
            'publish' => true,
            'featuredImageUpload' => $this->mediaOutputDir !== null,
            'seoMetadata' => true,
            'categories' => true,
            'tags' => true,
            'statusLookup' => true,
            'asyncProcessing' => false,
            'nativeScheduling' => false,
        ];
    }

    public function reserveNonce(string $siteId, string $nonce, int $timestampSec, int $ttlSeconds = 600, ?int $nowSec = null): bool
    {
        $now = $nowSec ?? time();
        $this->pdo->prepare('DELETE FROM gwa_nonces WHERE expires_at <= ?')->execute([$now]);
        try {
            $stmt = $this->pdo->prepare('INSERT INTO gwa_nonces (site_id, nonce, expires_at, created_at) VALUES (?, ?, ?, ?)');
            $stmt->execute([$siteId, $nonce, $timestampSec + $ttlSeconds, $now]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function getIdempotencyRecord(string $siteId, string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status_code, response_json, created_at FROM gwa_idempotency WHERE site_id = ? AND idempotency_key = ? LIMIT 1');
        $stmt->execute([$siteId, $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'statusCode' => (int) $row['status_code'],
            'body' => json_decode((string) $row['response_json'], true) ?: [],
            'createdAt' => (string) $row['created_at'],
        ];
    }

    public function saveIdempotencyRecord(string $siteId, string $key, int $statusCode, array $body): void
    {
        $driver = strtolower((string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $sql = match ($driver) {
            'pgsql' => 'INSERT INTO gwa_idempotency (site_id, idempotency_key, status_code, response_json, created_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT (site_id, idempotency_key) DO NOTHING',
            'mysql' => 'INSERT IGNORE INTO gwa_idempotency (site_id, idempotency_key, status_code, response_json, created_at) VALUES (?, ?, ?, ?, ?)',
            default => 'INSERT OR IGNORE INTO gwa_idempotency (site_id, idempotency_key, status_code, response_json, created_at) VALUES (?, ?, ?, ?, ?)',
        };
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$siteId, $key, $statusCode, json_encode($body, JSON_UNESCAPED_SLASHES), gmdate('c')]);
    }

    public function deleteArticle(string $externalArticleId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare('DELETE FROM gwa_articles WHERE external_article_id = ?');
            $stmt->execute([$externalArticleId]);
            $deleted = $stmt->rowCount() > 0;
            $this->pdo->commit();
            return $deleted;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function findArticleByExternalId(string $externalArticleId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gwa_articles WHERE external_article_id = ? LIMIT 1');
        $stmt->execute([$externalArticleId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    public function createArticle(array $article): array
    {
        $this->pdo->beginTransaction();
        try {
            $existing = $this->findArticleByExternalId((string) $article['externalArticleId']);
            if ($existing) {
                $this->pdo->commit();
                return $existing;
            }
            $now = gmdate('c');
            $slug = HtmlSanitizer::sanitizeSlug((string) ($article['slug'] ?? $article['title']));
            $customerId = 'art_' . bin2hex(random_bytes(8));
            $isTest = !empty($article['isTestArticle']);
            $publishedUrl = ($article['status'] ?? 'draft') === 'published' && !$isTest
                ? "{$this->siteUrl}{$this->blogBasePath}/{$slug}"
                : "{$this->siteUrl}{$this->blogBasePath}/preview/{$slug}";

            $stmt = $this->pdo->prepare('
                INSERT INTO gwa_articles (
                    customer_article_id, external_article_id, slug, title, excerpt,
                    content_html, content_markdown, seo_title, seo_description, canonical_url,
                    featured_image_url, featured_image_alt_text, categories_json, tags_json,
                    author_name, status, published_url, published_at, scheduled_for, language,
                    is_test_article, updated_at, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                $customerId,
                (string) $article['externalArticleId'],
                $slug,
                (string) $article['title'],
                (string) ($article['excerpt'] ?? ''),
                (string) $article['sanitizedHtml'],
                (string) ($article['contentMarkdown'] ?? ''),
                (string) ($article['seoTitle'] ?? $article['title']),
                (string) ($article['seoDescription'] ?? $article['excerpt'] ?? ''),
                (string) ($article['canonicalUrl'] ?? $publishedUrl),
                $article['storedFeaturedImageUrl'] ?? ($article['featuredImage']['url'] ?? null),
                $article['featuredImage']['altText'] ?? null,
                json_encode($article['categories'] ?? [], JSON_UNESCAPED_SLASHES),
                json_encode($article['tags'] ?? [], JSON_UNESCAPED_SLASHES),
                $article['author']['name'] ?? ($article['author']['brandName'] ?? null),
                (string) ($article['status'] ?? 'draft'),
                $publishedUrl,
                $article['publishedAt'] ?? (($article['status'] ?? '') === 'published' ? $now : null),
                $article['scheduledFor'] ?? null,
                (string) ($article['language'] ?? 'en'),
                $isTest ? 1 : 0,
                $now,
                $now,
            ]);
            $this->pdo->commit();
            return $this->findArticleByExternalId((string) $article['externalArticleId']) ?? [];
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function updateArticle(string $externalArticleId, array $patch): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $existing = $this->findArticleByExternalId($externalArticleId);
            if (!$existing) {
                $this->pdo->commit();
                return null;
            }
            $slug = isset($patch['slug']) ? HtmlSanitizer::sanitizeSlug((string) $patch['slug']) : $existing['slug'];
            $status = (string) ($patch['status'] ?? $existing['status']);
            $publishedUrl = $status === 'published' && empty($existing['isTestArticle'])
                ? "{$this->siteUrl}{$this->blogBasePath}/{$slug}"
                : $existing['publishedUrl'];
            $now = gmdate('c');

            $stmt = $this->pdo->prepare('
                UPDATE gwa_articles SET
                    slug = ?, title = ?, excerpt = ?, content_html = ?, content_markdown = ?,
                    seo_title = ?, seo_description = ?, featured_image_url = ?, categories_json = ?,
                    tags_json = ?, status = ?, published_url = ?, updated_at = ?
                WHERE external_article_id = ?
            ');
            $stmt->execute([
                $slug,
                $patch['title'] ?? $existing['title'],
                $patch['excerpt'] ?? $existing['excerpt'],
                $patch['sanitizedHtml'] ?? $existing['contentHtml'],
                $patch['contentMarkdown'] ?? $existing['contentMarkdown'],
                $patch['seoTitle'] ?? $existing['seoTitle'],
                $patch['seoDescription'] ?? $existing['seoDescription'],
                $patch['storedFeaturedImageUrl'] ?? $existing['featuredImageUrl'],
                json_encode($patch['categories'] ?? $existing['categories'], JSON_UNESCAPED_SLASHES),
                json_encode($patch['tags'] ?? $existing['tags'], JSON_UNESCAPED_SLASHES),
                $status,
                $publishedUrl,
                $now,
                $externalArticleId,
            ]);
            $this->pdo->commit();
            return $this->findArticleByExternalId($externalArticleId);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function storeFeaturedImage(array $image): array
    {
        if (!$this->mediaOutputDir) {
            return ['url' => $image['sourceUrl']];
        }
        $ext = preg_replace('/[^a-z0-9.]/i', '', pathinfo($image['filename'], PATHINFO_EXTENSION)) ?: 'png';
        $safe = HtmlSanitizer::sanitizeSlug($image['slug']);
        $hash = substr(hash('sha256', $image['bytes']), 0, 10);
        $fname = "{$safe}-{$hash}.{$ext}";
        file_put_contents(rtrim($this->mediaOutputDir, '/') . '/' . $fname, $image['bytes']);
        return ['url' => "{$this->siteUrl}{$this->mediaPublicPrefix}/{$fname}"];
    }

    /** @return array<int, array<string, mixed>> */
    public function listPublicArticles(): array
    {
        $stmt = $this->pdo->query("SELECT * FROM gwa_articles WHERE is_test_article = 0 AND status = 'published' ORDER BY created_at DESC");
        $rows = $stmt ? $stmt->fetchAll(\PDO::FETCH_ASSOC) : [];
        return array_map(fn(array $r): array => $this->mapRow($r), $rows);
    }

    /** @return array<string, mixed>|null */
    public function getPublicArticleBySlug(string $slug): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM gwa_articles WHERE slug = ? AND is_test_article = 0 AND status = 'published' LIMIT 1");
        $stmt->execute([$slug]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $this->mapRow($row) : null;
    }

    /** @param array<string, mixed> $row
     * @return array<string, mixed> */
    private function mapRow(array $row): array
    {
        return [
            'externalArticleId' => (string) $row['external_article_id'],
            'customerArticleId' => (string) $row['customer_article_id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'excerpt' => (string) ($row['excerpt'] ?? ''),
            'contentHtml' => (string) ($row['content_html'] ?? ''),
            'contentMarkdown' => (string) ($row['content_markdown'] ?? ''),
            'seoTitle' => (string) ($row['seo_title'] ?? ''),
            'seoDescription' => (string) ($row['seo_description'] ?? ''),
            'canonicalUrl' => $row['canonical_url'],
            'featuredImageUrl' => $row['featured_image_url'],
            'featuredImageAltText' => $row['featured_image_alt_text'],
            'categories' => json_decode((string) ($row['categories_json'] ?? '[]'), true) ?: [],
            'tags' => json_decode((string) ($row['tags_json'] ?? '[]'), true) ?: [],
            'status' => (string) ($row['status'] ?? 'draft'),
            'publishedUrl' => $row['published_url'],
            'publishedAt' => $row['published_at'],
            'scheduledFor' => $row['scheduled_for'],
            'language' => (string) ($row['language'] ?? 'en'),
            'isTestArticle' => ((int) ($row['is_test_article'] ?? 0)) === 1,
            'updatedAt' => (string) $row['updated_at'],
        ];
    }
}
