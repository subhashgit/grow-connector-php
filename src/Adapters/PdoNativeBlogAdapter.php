<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Adapters;

use GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowAImaster\WebsiteConnector\Contracts\NativeSchemaAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowAImaster\WebsiteConnector\Exceptions\ConnectorHttpException;
use GrowAImaster\WebsiteConnector\HtmlSanitizer;
use GrowAImaster\WebsiteConnector\NativeSchemaMapper;

/**
 * Multi-database PDO Native Blog Adapter supporting SQLite, PostgreSQL, MySQL, and MariaDB.
 * Discovers customer native tables & FKs directly and writes straight into customer tables.
 */
class PdoNativeBlogAdapter implements NativeSchemaAdapterInterface, NonceStoreInterface, IdempotencyStoreInterface
{
    private \PDO $pdo;
    private string $driver;
    private string $siteUrl;
    private string $blogBasePath;
    private ?string $mediaOutputDir;
    private string $mediaPublicPrefix;
    /** @var array<string, mixed>|null */
    private ?array $activeMapping;

    /** @param array<string, mixed>|null $activeMapping */
    public function __construct(
        \PDO $pdo,
        string $siteUrl,
        string $blogBasePath = '/blog',
        ?string $mediaOutputDir = null,
        string $mediaPublicPrefix = '/api/growaimaster/v1/media',
        ?array $activeMapping = null
    ) {
        $this->pdo = $pdo;
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->driver = strtolower((string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME));
        $this->siteUrl = rtrim($siteUrl, '/');
        $this->blogBasePath = '/' . trim($blogBasePath, '/');
        $this->mediaOutputDir = $mediaOutputDir;
        $this->mediaPublicPrefix = '/' . trim($mediaPublicPrefix, '/');
        $this->activeMapping = $activeMapping;
        if ($this->mediaOutputDir && !is_dir($this->mediaOutputDir)) {
            mkdir($this->mediaOutputDir, 0775, true);
        }
        $this->initMetaTables();
    }

    public function getStorageMode(): string
    {
        return 'native';
    }

    public function getDatabaseType(): string
    {
        return match ($this->driver) {
            'pgsql' => 'postgresql',
            'mysql' => 'mysql',
            'sqlite' => 'sqlite',
            default => 'custom_orm',
        };
    }

    public function getOrmAdapter(): ?string
    {
        return 'pdo';
    }

    public function getMediaOutputDir(): ?string
    {
        return $this->mediaOutputDir;
    }

    public function isEphemeral(): bool
    {
        return false;
    }

    private function initMetaTables(): void
    {
        $longText = $this->driver === 'mysql' ? 'LONGTEXT' : 'TEXT';
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS gwa_native_article_links (
                external_article_id VARCHAR(191) PRIMARY KEY,
                target_table VARCHAR(191) NOT NULL,
                native_record_id VARCHAR(191) NOT NULL,
                slug VARCHAR(255) NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'published',
                mapping_version_hash VARCHAR(128),
                updated_at VARCHAR(64) NOT NULL
            )
        ");
        try {
            $this->pdo->exec("ALTER TABLE gwa_native_article_links ADD COLUMN status VARCHAR(40) NOT NULL DEFAULT 'published'");
        } catch (\Throwable) {
            // Column already exists
        }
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

    private function quoteIdent(string $ident): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $ident)) {
            throw new ConnectorHttpException('INVALID_IDENTIFIER', "Unsafe SQL identifier: {$ident}", 400);
        }
        $parts = explode('.', $ident);
        return implode('.', array_map(fn(string $p): string => $this->driver === 'mysql' ? "`{$p}`" : "\"{$p}\"", $parts));
    }

    public function healthCheck(): bool
    {
        $this->pdo->query('SELECT 1');
        return true;
    }

    public function capabilities(): array
    {
        return [
            'createArticle' => true,
            'updateArticle' => true,
            'deleteArticle' => true,
            'drafts' => true,
            'publish' => true,
            'featuredImageUpload' => $this->mediaOutputDir !== null,
            'seoMetadata' => true,
            'categories' => true,
            'tags' => true,
            'statusLookup' => true,
            'asyncProcessing' => false,
            'nativeScheduling' => false,
            'schemaDiscovery' => true,
            'nativeMapping' => true,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function introspectModels(): array
    {
        if ($this->driver === 'sqlite') {
            $tables = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
            $models = [];
            foreach ($tables as $t) {
                $tName = (string) $t;
                $cols = $this->pdo->query("PRAGMA table_info(" . $this->quoteIdent($tName) . ")")->fetchAll(\PDO::FETCH_ASSOC);
                $fks = $this->pdo->query("PRAGMA foreign_key_list(" . $this->quoteIdent($tName) . ")")->fetchAll(\PDO::FETCH_ASSOC);
                $fkByCol = [];
                $rels = [];
                foreach ($fks as $fk) {
                    $fkByCol[(string) $fk['from']] = [
                        'targetTable' => (string) $fk['table'],
                        'targetColumn' => (string) ($fk['to'] ?: 'id'),
                        'relationType' => 'many_to_one',
                    ];
                    $rels[] = [
                        'name' => (string) $fk['table'],
                        'relationType' => 'belongsTo',
                        'localField' => (string) $fk['from'],
                        'targetModel' => (string) $fk['table'],
                        'targetTable' => (string) $fk['table'],
                        'foreignKeyColumn' => (string) $fk['from'],
                    ];
                }
                $fields = [];
                foreach ($cols as $c) {
                    $rawT = (string) ($c['type'] ?: 'TEXT');
                    $isPk = ((int) $c['pk']) > 0;
                    $isAutoInt = $isPk && stripos($rawT, 'int') !== false;
                    $fields[] = [
                        'name' => (string) $c['name'],
                        'dbColumn' => (string) $c['name'],
                        'dataType' => NativeSchemaMapper::mapSqlType($rawT),
                        'rawType' => $rawT,
                        'nullable' => ((int) $c['notnull']) === 0 && !$isPk,
                        'hasDefault' => $c['dflt_value'] !== null || $isAutoInt,
                        'defaultValue' => $c['dflt_value'],
                        'isPrimaryKey' => $isPk,
                        'isUnique' => $isPk,
                        'foreignKey' => $fkByCol[(string) $c['name']] ?? null,
                    ];
                }
                $models[] = ['name' => $tName, 'tableName' => $tName, 'confidenceScore' => 0, 'matchedSignals' => [], 'fields' => $fields, 'relationships' => $rels];
            }
            return NativeSchemaMapper::scoreAndRankBlogModels($models);
        }

        if ($this->driver === 'pgsql') {
            $tables = $this->pdo->query("SELECT table_schema, table_name FROM information_schema.tables WHERE table_schema NOT IN ('pg_catalog','information_schema') AND table_type='BASE TABLE' ORDER BY table_schema, table_name")->fetchAll(\PDO::FETCH_ASSOC);
            $cols = $this->pdo->query("SELECT table_schema, table_name, column_name, data_type, udt_name, is_nullable, column_default, character_maximum_length FROM information_schema.columns WHERE table_schema NOT IN ('pg_catalog','information_schema') ORDER BY ordinal_position")->fetchAll(\PDO::FETCH_ASSOC);
            $byTable = [];
            foreach ($cols as $c) {
                $tbl = $c['table_schema'] === 'public' ? $c['table_name'] : ($c['table_schema'] . '.' . $c['table_name']);
                $byTable[$tbl][] = [
                    'name' => (string) $c['column_name'],
                    'dbColumn' => (string) $c['column_name'],
                    'dataType' => NativeSchemaMapper::mapSqlType((string) $c['data_type']),
                    'rawType' => (string) $c['data_type'],
                    'nullable' => $c['is_nullable'] === 'YES',
                    'hasDefault' => $c['column_default'] !== null,
                    'defaultValue' => $c['column_default'],
                    'isPrimaryKey' => $c['column_name'] === 'id',
                    'maxLength' => $c['character_maximum_length'] ? (int) $c['character_maximum_length'] : null,
                ];
            }
            $models = [];
            foreach ($tables as $t) {
                $tbl = $t['table_schema'] === 'public' ? $t['table_name'] : ($t['table_schema'] . '.' . $t['table_name']);
                $models[] = ['name' => $tbl, 'tableName' => $tbl, 'confidenceScore' => 0, 'matchedSignals' => [], 'fields' => $byTable[$tbl] ?? [], 'relationships' => []];
            }
            return NativeSchemaMapper::scoreAndRankBlogModels($models);
        }

        // MySQL / MariaDB
        $dbName = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $colsStmt = $this->pdo->prepare("SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_KEY, EXTRA, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION");
        $colsStmt->execute([$dbName]);
        $byTable = [];
        foreach ($colsStmt->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $tName = (string) $c['TABLE_NAME'];
            $colType = (string) ($c['COLUMN_TYPE'] ?: $c['DATA_TYPE']);
            $enums = null;
            if (preg_match('/^enum\(/i', $colType) && preg_match_all("/'([^']+)'/", $colType, $em)) {
                $enums = $em[1];
            }
            $byTable[$tName][] = [
                'name' => (string) $c['COLUMN_NAME'],
                'dbColumn' => (string) $c['COLUMN_NAME'],
                'dataType' => $enums ? 'string' : NativeSchemaMapper::mapSqlType($colType),
                'rawType' => $colType,
                'nullable' => strtoupper((string) $c['IS_NULLABLE']) === 'YES',
                'hasDefault' => $c['COLUMN_DEFAULT'] !== null || stripos((string) $c['EXTRA'], 'auto_increment') !== false,
                'isPrimaryKey' => $c['COLUMN_KEY'] === 'PRI',
                'enumValues' => $enums,
                'maxLength' => $c['CHARACTER_MAXIMUM_LENGTH'] ? (int) $c['CHARACTER_MAXIMUM_LENGTH'] : null,
            ];
        }
        $models = [];
        foreach ($byTable as $tName => $fList) {
            $models[] = ['name' => $tName, 'tableName' => $tName, 'confidenceScore' => 0, 'matchedSignals' => [], 'fields' => $fList, 'relationships' => []];
        }
        return NativeSchemaMapper::scoreAndRankBlogModels($models);
    }

    public function discoverSchema(): array
    {
        $ranked = $this->introspectModels();
        $top = null;
        foreach ($ranked as $m) {
            if (($m['confidenceScore'] ?? 0) >= 25) { $top = $m; break; }
        }
        $top ??= ($ranked[0] ?? null);
        $sugg = $top ? NativeSchemaMapper::suggestFieldMapping($top, $ranked) : null;
        return [
            'ok' => true,
            'storageMode' => 'native',
            'databaseType' => $this->getDatabaseType(),
            'ormAdapter' => 'pdo',
            'schemaVersionHash' => NativeSchemaMapper::computeSchemaVersionHash($ranked),
            'candidateModels' => $ranked,
            'recommendedModel' => $top['tableName'] ?? null,
            'suggestedMapping' => $sugg,
            'suggestedRelationships' => $sugg['relationshipMapping'] ?? [],
            'suggestedStatusTranslations' => $sugg['statusTranslations'] ?? [],
            'discoveredAt' => gmdate('c'),
        ];
    }

    public function validateMapping(array $req): array
    {
        $models = $this->introspectModels();
        $targetName = (string) ($req['targetModel'] ?? '');
        $target = null;
        foreach ($models as $m) {
            if ($m['tableName'] === $targetName || $m['name'] === $targetName) { $target = $m; break; }
        }
        if (!$target) {
            return [
                'ok' => false, 'valid' => false, 'targetModel' => $targetName,
                'schemaVersionHash' => NativeSchemaMapper::computeSchemaVersionHash($models),
                'driftDetected' => true, 'requiredMissing' => [], 'typeMismatches' => [], 'fkIssues' => [],
                'errors' => ["Target model '{$targetName}' does not exist."], 'warnings' => [],
            ];
        }
        return NativeSchemaMapper::buildAndValidateNativePayload(
            $target,
            is_array($req['mapping'] ?? null) ? $req['mapping'] : [],
            is_array($req['relationshipMapping'] ?? null) ? $req['relationshipMapping'] : [],
            is_array($req['statusTranslations'] ?? null) ? $req['statusTranslations'] : [],
            is_array($req['defaultValues'] ?? null) ? $req['defaultValues'] : [],
            isset($req['schemaVersionHash']) ? (string) $req['schemaVersionHash'] : null,
            is_array($req['sampleArticle'] ?? null) ? $req['sampleArticle'] : []
        );
    }

    public function previewMapping(array $req): array
    {
        return $this->validateMapping($req);
    }

    public function reserveNonce(string $siteId, string $nonce, int $timestampSec, int $ttlSeconds = 600, ?int $nowSec = null): bool
    {
        $now = $nowSec ?? time();
        $exp = $timestampSec + $ttlSeconds;
        $this->pdo->prepare('DELETE FROM gwa_nonces WHERE expires_at <= ?')->execute([$now]);
        $chk = $this->pdo->prepare('SELECT 1 FROM gwa_nonces WHERE site_id = ? AND nonce = ? LIMIT 1');
        $chk->execute([$siteId, $nonce]);
        if ($chk->fetchColumn()) return false;
        $this->pdo->prepare('INSERT INTO gwa_nonces (site_id, nonce, expires_at, created_at) VALUES (?, ?, ?, ?)')->execute([$siteId, $nonce, $exp, $now]);
        return true;
    }

    public function getIdempotencyRecord(string $siteId, string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT status_code, response_json, created_at FROM gwa_idempotency WHERE site_id = ? AND idempotency_key = ? LIMIT 1');
        $stmt->execute([$siteId, $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) return null;
        return ['statusCode' => (int) $row['status_code'], 'body' => json_decode((string) $row['response_json'], true) ?: [], 'createdAt' => (string) $row['created_at']];
    }

    public function saveIdempotencyRecord(string $siteId, string $key, int $statusCode, array $body): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO gwa_idempotency (site_id, idempotency_key, status_code, response_json, created_at) VALUES (?, ?, ?, ?, ?)');
        try {
            $stmt->execute([$siteId, $key, $statusCode, json_encode($body, JSON_UNESCAPED_SLASHES), gmdate('c')]);
        } catch (\PDOException) {
            // ignore concurrent idempotency duplicate
        }
    }

    private function resolveFk(string $table, string $matchField, mixed $matchVal, array $extra, array $models, bool $allowCreate): mixed
    {
        $pkCol = 'id';
        $tm = null;
        foreach ($models as $m) {
            if ($m['tableName'] === $table) {
                $tm = $m;
                foreach ($m['fields'] ?? [] as $f) {
                    if (!empty($f['isPrimaryKey'])) { $pkCol = $f['name']; break; }
                }
                break;
            }
        }
        $qTbl = $this->quoteIdent($table);
        $qPk = $this->quoteIdent($pkCol);
        $qMf = $this->quoteIdent($matchField);
        $stmt = $this->pdo->prepare("SELECT {$qPk} FROM {$qTbl} WHERE {$qMf} = ? LIMIT 1");
        $stmt->execute([$matchVal]);
        $found = $stmt->fetchColumn();
        if ($found !== false) return $found;
        if (!$allowCreate) {
            throw new ConnectorHttpException('FOREIGN_KEY_NOT_FOUND', "Referenced record not found in {$table}.", 422);
        }
        $row = array_merge([$matchField => $matchVal], $extra);
        if ($tm) {
            foreach ($tm['fields'] ?? [] as $f) {
                if (!empty($f['isPrimaryKey']) || !empty($f['nullable']) || !empty($f['hasDefault']) || array_key_exists($f['name'], $row)) continue;
                if ($f['name'] === 'slug') $row['slug'] = HtmlSanitizer::sanitizeSlug((string) $matchVal);
                elseif ($f['name'] === 'name' || $f['name'] === 'full_name') $row[$f['name']] = (string) $matchVal;
                elseif ($f['name'] === 'email') $row['email'] = HtmlSanitizer::sanitizeSlug((string) $matchVal) . '@editorial.local';
                elseif (in_array(strtolower((string) $f['name']), ['created_at', 'updated_at'], true)) $row[$f['name']] = gmdate('c');
            }
        }
        $cols = array_keys($row);
        $ins = $this->pdo->prepare("INSERT INTO {$qTbl} (" . implode(', ', array_map(fn($c) => $this->quoteIdent($c), $cols)) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
        $ins->execute(array_values($row));
        return $this->pdo->lastInsertId();
    }

    public function createArticle(array $article): array
    {
        $extId = (string) $article['externalArticleId'];
        $existing = $this->findArticleByExternalId($extId);
        if ($existing) return $existing;

        $disc = $this->discoverSchema();
        $mapping = is_array($article['nativeMapping'] ?? null)
            ? $article['nativeMapping']
            : ($this->activeMapping ?? $disc['suggestedMapping']);
        if (!is_array($mapping) || empty($mapping['targetTable'])) {
            throw new ConnectorHttpException('NO_BLOG_MODEL_MAPPED', 'No native blog table mapped.', 422);
        }
        $model = null;
        foreach ($disc['candidateModels'] as $m) {
            if ($m['tableName'] === $mapping['targetTable']) { $model = $m; break; }
        }
        if (!$model) {
            throw new ConnectorHttpException('TARGET_MODEL_NOT_FOUND', 'Target blog table not found.', 409);
        }

        $val = NativeSchemaMapper::buildAndValidateNativePayload(
            $model,
            $mapping['fields'] ?? [],
            $mapping['relationshipMapping'] ?? [],
            $mapping['statusTranslations'] ?? [],
            $mapping['defaultValues'] ?? [],
            $mapping['schemaVersionHash'] ?? null,
            $article
        );
        if (!$val['valid']) {
            throw new ConnectorHttpException('MAPPING_VALIDATION_FAILED', implode(' ', $val['errors']), 422);
        }

        $row = $val['dryRunRecord'];
        $rels = $mapping['relationshipMapping'] ?? [];
        if (is_array($rels['author'] ?? null) && ($rels['author']['strategy'] ?? '') === 'lookup_or_create' && !empty($rels['author']['foreignKeyField']) && !empty($rels['author']['targetTable'])) {
            $mf = (string) ($rels['author']['matchField'] ?? 'name');
            $mv = $mf === 'email' ? ($rels['author']['defaultAuthorEmail'] ?? 'editorial@growaimaster.com') : ($rels['author']['defaultAuthorName'] ?? ($article['authorName'] ?? 'GrowAImaster Editorial'));
            $row[$rels['author']['foreignKeyField']] = $this->resolveFk((string) $rels['author']['targetTable'], $mf, $mv, [], $disc['candidateModels'], true);
        }
        if (is_array($rels['category'] ?? null) && ($rels['category']['strategy'] ?? '') === 'lookup_or_create' && !empty($rels['category']['foreignKeyField']) && !empty($rels['category']['targetTable'])) {
            $cat = (string) ($rels['category']['defaultCategoryName'] ?? ($article['categories'][0] ?? 'Guides'));
            $mf = (string) ($rels['category']['matchField'] ?? 'slug');
            $row[$rels['category']['foreignKeyField']] = $this->resolveFk((string) $rels['category']['targetTable'], $mf, $mf === 'slug' ? HtmlSanitizer::sanitizeSlug($cat) : $cat, ['name' => $cat, 'slug' => HtmlSanitizer::sanitizeSlug($cat)], $disc['candidateModels'], (bool) ($rels['category']['allowCreate'] ?? true));
        }

        $slugEntry = $mapping['fields']['slug'] ?? null;
        $slugCol = is_string($slugEntry) ? $slugEntry : (is_array($slugEntry) ? ($slugEntry['targetField'] ?? null) : null);
        $finalSlug = HtmlSanitizer::sanitizeSlug((string) ($article['slug'] ?? $article['title']));
        if ($slugCol && isset($row[$slugCol])) {
            $base = HtmlSanitizer::sanitizeSlug((string) $row[$slugCol]);
            $cand = $base;
            for ($s = 2; $s <= 15; $s++) {
                $st = $this->pdo->prepare("SELECT 1 FROM " . $this->quoteIdent($model['tableName']) . " WHERE " . $this->quoteIdent($slugCol) . " = ? LIMIT 1");
                $st->execute([$cand]);
                if (!$st->fetchColumn()) break;
                $cand = "{$base}-{$s}";
            }
            $finalSlug = $cand;
            $row[$slugCol] = $finalSlug;
        }

        $cols = array_keys($row);
        $vals = array_map(static fn($v) => is_bool($v) ? ($v ? 1 : 0) : $v, array_values($row));
        $ins = $this->pdo->prepare("INSERT INTO " . $this->quoteIdent($model['tableName']) . " (" . implode(', ', array_map(fn($c) => $this->quoteIdent($c), $cols)) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
        $ins->execute($vals);
        $nativeId = (string) ($this->pdo->lastInsertId() ?: bin2hex(random_bytes(8)));

        if (is_array($rels['tags'] ?? null) && ($rels['tags']['strategy'] ?? '') === 'many_to_many' && !empty($rels['tags']['joinTable']) && !empty($rels['tags']['targetTable']) && is_array($article['tags'] ?? null)) {
            foreach (array_slice($article['tags'], 0, 15) as $t) {
                $ts = HtmlSanitizer::sanitizeSlug((string) $t);
                $tid = $this->resolveFk((string) $rels['tags']['targetTable'], (string) ($rels['tags']['tagSlugField'] ?? 'slug'), $ts, [(string) ($rels['tags']['tagNameField'] ?? 'name') => (string) $t, 'slug' => $ts], $disc['candidateModels'], true);
                $this->pdo->prepare("INSERT OR IGNORE INTO " . $this->quoteIdent((string) $rels['tags']['joinTable']) . " (" . $this->quoteIdent((string) $rels['tags']['localKey']) . ", " . $this->quoteIdent((string) $rels['tags']['foreignKey']) . ") VALUES (?, ?)")->execute([$nativeId, $tid]);
            }
        }

        $canonStatus = (string) ($article['status'] ?? 'draft');
        $this->pdo->prepare("INSERT INTO gwa_native_article_links (external_article_id, target_table, native_record_id, slug, status, mapping_version_hash, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)")->execute([$extId, $model['tableName'], $nativeId, $finalSlug, $canonStatus, $val['schemaVersionHash'], gmdate('c')]);
        $this->activeMapping = $mapping;

        return $this->findArticleByExternalId($extId) ?? [
            'externalArticleId' => $extId, 'customerArticleId' => $nativeId, 'slug' => $finalSlug,
            'status' => $canonStatus,
            'publishedUrl' => $canonStatus === 'published' ? "{$this->siteUrl}{$this->blogBasePath}/{$finalSlug}" : null,
            'featuredImageUrl' => $article['storedFeaturedImageUrl'] ?? null, 'updatedAt' => gmdate('c'),
        ];
    }

    public function findArticleByExternalId(string $externalArticleId): ?array
    {
        $st = $this->pdo->prepare('SELECT target_table, native_record_id, slug, status, updated_at FROM gwa_native_article_links WHERE external_article_id = ? LIMIT 1');
        $st->execute([$externalArticleId]);
        $link = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$link) return null;
        $status = (string) ($link['status'] ?? 'published');
        return [
            'externalArticleId' => $externalArticleId,
            'customerArticleId' => (string) $link['native_record_id'],
            'slug' => (string) $link['slug'],
            'status' => $status,
            'publishedUrl' => $status === 'published' ? "{$this->siteUrl}{$this->blogBasePath}/{$link['slug']}" : null,
            'featuredImageUrl' => null,
            'updatedAt' => (string) $link['updated_at'],
        ];
    }

    public function updateArticle(string $externalArticleId, array $patch): ?array
    {
        $st = $this->pdo->prepare('SELECT target_table, native_record_id, status FROM gwa_native_article_links WHERE external_article_id = ? LIMIT 1');
        $st->execute([$externalArticleId]);
        $link = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$link) return null;
        $mapFields = $this->activeMapping['fields'] ?? [];
        $updates = [];
        foreach (['title' => $patch['title'] ?? null, 'contentHtml' => $patch['sanitizedHtml'] ?? ($patch['contentHtml'] ?? null), 'seoTitle' => $patch['seoTitle'] ?? null, 'seoDescription' => $patch['seoDescription'] ?? null, 'status' => $patch['status'] ?? null] as $ck => $pv) {
            if ($pv === null) continue;
            $e = $mapFields[$ck] ?? null;
            $tf = is_string($e) ? $e : (is_array($e) ? ($e['targetField'] ?? null) : null);
            if ($tf) {
                $val = $pv;
                if ($ck === 'status' && is_string($pv) && is_array($this->activeMapping['statusTranslations'] ?? null)) {
                    $stTrans = $this->activeMapping['statusTranslations'];
                    if (array_key_exists(strtolower($pv), $stTrans)) {
                        $val = $stTrans[strtolower($pv)];
                    }
                }
                $updates[$tf] = $val;
            }
        }
        if ($updates) {
            $sets = implode(', ', array_map(fn($c) => $this->quoteIdent($c) . ' = ?', array_keys($updates)));
            $this->pdo->prepare("UPDATE " . $this->quoteIdent((string) $link['target_table']) . " SET {$sets} WHERE id = ?")->execute([...array_values($updates), $link['native_record_id']]);
        }
        $nextStatus = (string) ($patch['status'] ?? $link['status'] ?? 'published');
        $this->pdo->prepare('UPDATE gwa_native_article_links SET status = ?, updated_at = ? WHERE external_article_id = ?')->execute([$nextStatus, gmdate('c'), $externalArticleId]);
        return $this->findArticleByExternalId($externalArticleId);
    }

    public function deleteArticle(string $externalArticleId): bool
    {
        $st = $this->pdo->prepare('SELECT target_table, native_record_id FROM gwa_native_article_links WHERE external_article_id = ? LIMIT 1');
        $st->execute([$externalArticleId]);
        $link = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$link) return false;
        $this->pdo->prepare("DELETE FROM " . $this->quoteIdent((string) $link['target_table']) . " WHERE id = ?")->execute([$link['native_record_id']]);
        $this->pdo->prepare('DELETE FROM gwa_native_article_links WHERE external_article_id = ?')->execute([$externalArticleId]);
        return true;
    }

    public function storeFeaturedImage(array $image): array
    {
        if (!$this->mediaOutputDir) return ['url' => $image['sourceUrl']];
        $ext = preg_replace('/[^a-z0-9.]/i', '', pathinfo($image['filename'], PATHINFO_EXTENSION)) ?: 'png';
        $safe = HtmlSanitizer::sanitizeSlug($image['slug']);
        $fname = "{$safe}-" . substr(hash('sha256', $image['bytes']), 0, 10) . ".{$ext}";
        file_put_contents(rtrim($this->mediaOutputDir, '/') . '/' . $fname, $image['bytes']);
        return ['url' => "{$this->siteUrl}{$this->mediaPublicPrefix}/{$fname}"];
    }
}
