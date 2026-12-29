<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector;

final class NativeSchemaMapper
{
    /** @var array<int, string> */
    private const SYSTEM_PATTERNS = [
        '/^gwa_/',
        '/^migrations?$/',
        '/^schema_migrations$/',
        '/^failed_jobs$/',
        '/^password_resets$/',
        '/^personal_access_tokens$/',
        '/^(users?|sessions?|accounts?|tokens?|audit_logs?|jobs?|queues?|cache)$/',
    ];

    /** @var array<string, array<int, string>> */
    private const SYNONYMS = [
        'title' => ['title', 'headline', 'post_title', 'article_title', 'heading', 'name', 'subject', 'h1'],
        'slug' => ['slug', 'url_slug', 'permalink', 'path_slug', 'post_slug', 'handle', 'uri_slug'],
        'contentHtml' => ['content_html', 'body_html', 'html_content', 'content', 'body', 'article_body', 'rich_text', 'html'],
        'contentMarkdown' => ['content_markdown', 'markdown', 'md_content', 'body_markdown', 'markdown_body', 'raw_markdown'],
        'excerpt' => ['excerpt', 'summary', 'short_description', 'short_desc', 'teaser', 'subtitle', 'lead', 'abstract'],
        'seoTitle' => ['seo_title', 'meta_title', 'og_title', 'search_title'],
        'seoDescription' => ['seo_description', 'meta_description', 'meta_desc', 'og_description', 'search_description'],
        'canonicalUrl' => ['canonical_url', 'canonical_link', 'canonical'],
        'featuredImageUrl' => ['featured_image_url', 'featured_image', 'cover_image_url', 'cover_image', 'cover_url', 'hero_image', 'hero_img', 'thumbnail_url', 'image_url', 'image'],
        'featuredImageAlt' => ['featured_image_alt', 'featured_image_alt_text', 'cover_image_alt', 'cover_alt', 'image_alt', 'alt_text'],
        'status' => ['status', 'publish_status', 'publishing_status', 'state', 'post_status', 'article_status', 'is_published', 'published'],
        'publishedAt' => ['published_at', 'pub_date', 'publish_date', 'released_at'],
        'scheduledFor' => ['scheduled_for', 'scheduled_at', 'publish_at'],
        'language' => ['language', 'locale', 'lang', 'language_code'],
        'schemaJsonLd' => ['schema_json_ld', 'json_ld', 'structured_data', 'schema_org'],
        'externalId' => ['external_article_id', 'external_id', 'gwa_external_id', 'source_id'],
        'authorId' => ['author_id', 'user_id', 'writer_id', 'created_by', 'created_by_id', 'author_ref'],
        'authorName' => ['author_name', 'author', 'writer_name', 'byline'],
        'categoryId' => ['category_id', 'cat_id', 'primary_category_id', 'topic_id'],
        'categoryName' => ['category_name', 'category', 'primary_category', 'section'],
        'tags' => ['tags', 'tag_list', 'keywords', 'topics', 'labels'],
        'createdAt' => ['created_at'],
        'updatedAt' => ['updated_at'],
    ];

    public static function norm(string $name): string
    {
        return trim((string) preg_replace('/_+/', '_', (string) preg_replace('/[^a-z0-9]/', '_', strtolower(trim($name)))), '_');
    }

    public static function normCompact(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower(trim($name)));
    }

    public static function mapSqlType(string $raw): string
    {
        $t = strtolower($raw);
        if (str_contains($t, 'bool') || str_contains($t, 'tinyint(1)')) return 'boolean';
        if (preg_match('/bigint|smallint|integer|\bint\b|serial/', $t) && !str_contains($t, 'interval')) return 'integer';
        if (preg_match('/numeric|decimal|real|double|float/', $t)) return 'float';
        if (str_contains($t, 'json')) return 'json';
        if (preg_match('/timestamp|datetime|\bdate\b/', $t)) return 'datetime';
        if (str_ends_with($t, '[]') || $t === 'array') return 'array';
        if (preg_match('/text|clob|longtext|mediumtext/', $t)) return 'text';
        if (str_contains($t, 'uuid')) return 'uuid';
        return 'string';
    }

    /** @param array<int, array<string, mixed>> $models */
    public static function computeSchemaVersionHash(array $models): string
    {
        usort($models, static fn(array $a, array $b): int => strcmp((string) ($a['tableName'] ?? ''), (string) ($b['tableName'] ?? '')));
        $canonical = [];
        foreach ($models as $m) {
            $fields = $m['fields'] ?? [];
            usort($fields, static fn(array $a, array $b): int => strcmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? '')));
            $normFields = [];
            foreach ($fields as $f) {
                $enums = $f['enumValues'] ?? [];
                sort($enums);
                $fk = $f['foreignKey'] ?? null;
                $normFields[] = [
                    'name' => $f['name'] ?? '',
                    'dataType' => $f['dataType'] ?? 'string',
                    'rawType' => $f['rawType'] ?? '',
                    'nullable' => (bool) ($f['nullable'] ?? true),
                    'hasDefault' => (bool) ($f['hasDefault'] ?? false),
                    'isPrimaryKey' => (bool) ($f['isPrimaryKey'] ?? false),
                    'isUnique' => (bool) ($f['isUnique'] ?? false),
                    'maxLength' => $f['maxLength'] ?? null,
                    'enumValues' => $enums,
                    'fk' => is_array($fk) ? ($fk['targetTable'] . '.' . $fk['targetColumn']) : null,
                ];
            }
            $canonical[] = ['tableName' => $m['tableName'] ?? '', 'fields' => $normFields];
        }
        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<int, array<string, mixed>> $models
     * @return array<int, array<string, mixed>>
     */
    public static function scoreAndRankBlogModels(array $models): array
    {
        $out = [];
        foreach ($models as $m) {
            $score = 0;
            $signals = $m['matchedSignals'] ?? [];
            $tableParts = explode('.', (string) ($m['tableName'] ?? ''));
            $base = end($tableParts) ?: '';
            foreach (self::SYSTEM_PATTERNS as $pat) {
                if (preg_match($pat, $base)) {
                    $score -= 60;
                    $signals[] = 'system_or_connector_table_penalty';
                    break;
                }
            }
            if (preg_match('/^(blog_?posts?|blog_?articles?|posts?|articles?)$/i', $base)) {
                $score += 48;
                $signals[] = 'exact_blog_table_name';
            } elseif (preg_match('/(blog|post|article|editorial|journal|news|story|publication)/i', $base)) {
                $score += 32;
                $signals[] = 'blog_semantic_table_name';
            } elseif (preg_match('/(content|pages?|entries?)/i', $base)) {
                $score += 16;
                $signals[] = 'content_semantic_table_name';
            }

            $fields = $m['fields'] ?? [];
            $norms = [];
            foreach ($fields as $f) {
                $norms[self::norm((string) $f['name'])] = true;
                $norms[self::normCompact((string) $f['name'])] = true;
            }
            $hasSyn = static function (string $key) use ($norms): bool {
                foreach (self::SYNONYMS[$key] ?? [] as $s) {
                    if (isset($norms[self::norm($s)]) || isset($norms[self::normCompact($s)])) {
                        return true;
                    }
                }
                return false;
            };
            if ($hasSyn('title')) { $score += 18; $signals[] = 'has_title_field'; }
            if ($hasSyn('slug')) { $score += 18; $signals[] = 'has_slug_field'; }
            if ($hasSyn('contentHtml') || $hasSyn('contentMarkdown')) { $score += 22; $signals[] = 'has_body_content_field'; }
            if ($hasSyn('status') || $hasSyn('publishedAt')) { $score += 10; $signals[] = 'has_publish_lifecycle_field'; }
            if ($hasSyn('seoTitle') || $hasSyn('seoDescription')) { $score += 8; $signals[] = 'has_seo_fields'; }
            if ($hasSyn('featuredImageUrl')) { $score += 6; $signals[] = 'has_media_field'; }
            if ($hasSyn('authorId') || $hasSyn('authorName')) { $score += 5; $signals[] = 'has_author_field'; }

            $m['confidenceScore'] = max(0, min(100, $score));
            $m['matchedSignals'] = array_values(array_unique($signals));
            $out[] = $m;
        }
        usort($out, static fn(array $a, array $b): int => ($b['confidenceScore'] <=> $a['confidenceScore']));
        return $out;
    }

    /** @param array<int, array<string, mixed>> $fields
     * @return array{field:array<string,mixed>, confidence:int}|null */
    public static function matchFieldForCanonical(string $canonKey, array $fields): ?array
    {
        $syns = self::SYNONYMS[$canonKey] ?? [];
        foreach ($syns as $idx => $syn) {
            $sn = self::norm($syn);
            $sc = self::normCompact($syn);
            foreach ($fields as $f) {
                $fn = self::norm((string) $f['name']);
                $fc = self::normCompact((string) $f['name']);
                if ($fn === $sn || $fc === $sc) {
                    return ['field' => $f, 'confidence' => max(60, 100 - $idx * 4)];
                }
            }
        }
        foreach (array_slice($syns, 0, 4) as $syn) {
            $sc = self::normCompact($syn);
            if (strlen($sc) < 4) continue;
            foreach ($fields as $f) {
                if (empty($f['isPrimaryKey']) && str_contains(self::normCompact((string) $f['name']), $sc)) {
                    return ['field' => $f, 'confidence' => 68];
                }
            }
        }
        return null;
    }

    /** @param array<string, mixed> $model
     * @param array<int, array<string, mixed>> $allModels
     * @return array<string, mixed> */
    public static function suggestFieldMapping(array $model, array $allModels): array
    {
        $fields = $model['fields'] ?? [];
        $keys = [
            'title', 'slug', 'contentHtml', 'contentMarkdown', 'excerpt', 'status',
            'seoTitle', 'seoDescription', 'canonicalUrl', 'featuredImageUrl', 'featuredImageAlt',
            'publishedAt', 'scheduledFor', 'language', 'schemaJsonLd', 'externalId',
            'authorId', 'authorName', 'categoryId', 'categoryName', 'tags', 'createdAt', 'updatedAt',
        ];
        $used = [];
        $map = [];
        $confs = [];
        foreach ($keys as $k) {
            $hit = self::matchFieldForCanonical($k, $fields);
            if (!$hit) continue;
            $f = $hit['field'];
            if (isset($used[$f['name']]) && $k !== 'authorId' && $k !== 'categoryId') continue;
            $used[$f['name']] = true;
            $map[$k] = [
                'targetField' => $f['name'],
                'transform' => ($f['dataType'] === 'boolean' && $k === 'status') ? 'boolean_flag' : (($f['dataType'] === 'json' && in_array($k, ['schemaJsonLd', 'tags'], true)) ? 'json_stringify' : 'direct'),
                'confidence' => $hit['confidence'],
                'source' => 'auto',
            ];
            $confs[] = $hit['confidence'];
        }

        // Status translation
        $statusTranslations = [];
        $stHit = self::matchFieldForCanonical('status', $fields);
        if ($stHit) {
            $sf = $stHit['field'];
            if ($sf['dataType'] === 'boolean' || str_starts_with(strtolower((string) $sf['name']), 'is_')) {
                $statusTranslations = ['draft' => false, 'published' => true, 'scheduled' => false];
            } elseif ($sf['dataType'] === 'integer') {
                $statusTranslations = ['draft' => 0, 'published' => 1, 'scheduled' => 2];
            } elseif (!empty($sf['enumValues'])) {
                $enums = $sf['enumValues'];
                $pick = static function (array $cands) use ($enums): string {
                    foreach ($enums as $e) {
                        if (in_array(strtolower((string) $e), $cands, true)) return (string) $e;
                    }
                    return (string) ($enums[0] ?? 'draft');
                };
                $statusTranslations = [
                    'draft' => $pick(['draft', 'unpublished', 'pending']),
                    'published' => $pick(['published', 'publish', 'live', 'active']),
                    'scheduled' => $pick(['scheduled', 'queued', 'draft']),
                ];
            } else {
                $statusTranslations = ['draft' => 'draft', 'published' => 'published', 'scheduled' => 'scheduled'];
            }
        }

        // Relationships
        $rels = [];
        foreach ($fields as $f) {
            if (empty($f['foreignKey'])) continue;
            $fk = $f['foreignKey'];
            $comb = $f['name'] . ' ' . $fk['targetTable'];
            if (!isset($rels['author']) && preg_match('/author|user|writer|creator/i', $comb)) {
                $rels['author'] = ['strategy' => 'lookup_or_create', 'targetTable' => $fk['targetTable'], 'foreignKeyField' => $f['name'], 'matchField' => 'name'];
            } elseif (!isset($rels['category']) && preg_match('/categor|topic|section/i', $comb)) {
                $rels['category'] = ['strategy' => 'lookup_or_create', 'targetTable' => $fk['targetTable'], 'foreignKeyField' => $f['name'], 'matchField' => 'slug', 'allowCreate' => true];
            }
        }

        $defaults = [];
        foreach ($fields as $f) {
            if (!empty($f['isPrimaryKey']) || !empty($f['nullable']) || !empty($f['hasDefault']) || isset($used[$f['name']]) || !empty($f['foreignKey'])) continue;
            if (!empty($f['enumValues'])) $defaults[$f['name']] = $f['enumValues'][0];
            elseif ($f['dataType'] === 'boolean') $defaults[$f['name']] = false;
            elseif (in_array(strtolower((string) $f['name']), ['locale', 'language', 'lang'], true)) $defaults[$f['name']] = 'en';
        }

        return [
            'mappingMode' => 'auto',
            'targetModel' => $model['name'],
            'targetTable' => $model['tableName'],
            'schemaVersionHash' => self::computeSchemaVersionHash([$model]),
            'confidenceScore' => count($confs) > 0 ? (int) round(array_sum($confs) / count($confs)) : 0,
            'fields' => $map,
            'statusTranslations' => $statusTranslations,
            'relationshipMapping' => $rels,
            'defaultValues' => $defaults,
        ];
    }

    /** Ensure empty associative map properties serialize as `{}` JSON objects rather than `[]`. */
    public static function formatHttpPayload(array $payload): array
    {
        foreach (['fields', 'statusTranslations', 'relationshipMapping', 'defaultValues', 'suggestedRelationships', 'suggestedStatusTranslations', 'dryRunRecord'] as $mapKey) {
            if (array_key_exists($mapKey, $payload) && is_array($payload[$mapKey]) && count($payload[$mapKey]) === 0) {
                $payload[$mapKey] = new \stdClass();
            }
        }
        if (isset($payload['suggestedMapping']) && is_array($payload['suggestedMapping'])) {
            $payload['suggestedMapping'] = self::formatHttpPayload($payload['suggestedMapping']);
        }
        return $payload;
    }

    /**
     * @param array<string, mixed> $model
     * @param array<string, mixed> $mapping
     * @param array<string, mixed> $relationshipMapping
     * @param array<string, mixed> $statusTranslations
     * @param array<string, mixed> $defaultValues
     * @param array<string, mixed> $sampleArticle
     * @return array<string, mixed>
     */
    public static function buildAndValidateNativePayload(
        array $model,
        array|object $mapping,
        array|object $relationshipMapping = [],
        array|object $statusTranslations = [],
        array|object $defaultValues = [],
        ?string $expectedSchemaHash = null,
        array $sampleArticle = []
    ): array {
        $mapping = is_array($mapping) ? $mapping : (array) $mapping;
        $relationshipMapping = is_array($relationshipMapping) ? $relationshipMapping : (array) $relationshipMapping;
        $statusTranslations = is_array($statusTranslations) ? $statusTranslations : (array) $statusTranslations;
        $defaultValues = is_array($defaultValues) ? $defaultValues : (array) $defaultValues;
        $currHash = self::computeSchemaVersionHash([$model]);
        $drift = $expectedSchemaHash !== null && $expectedSchemaHash !== '' && $expectedSchemaHash !== $currHash;
        $fieldByName = [];
        foreach ($model['fields'] ?? [] as $f) {
            $fieldByName[$f['name']] = $f;
        }

        $sample = array_merge([
            'externalArticleId' => 'sample-gwa-art-001',
            'title' => 'How Automated AI Publishing Works',
            'slug' => HtmlSanitizer::sanitizeSlug((string) ($sampleArticle['slug'] ?? $sampleArticle['title'] ?? 'how-automated-ai-publishing-works')),
            'contentHtml' => HtmlSanitizer::sanitizeHtml((string) ($sampleArticle['sanitizedHtml'] ?? $sampleArticle['contentHtml'] ?? '<p>Validated content.</p>')),
            'contentMarkdown' => (string) ($sampleArticle['contentMarkdown'] ?? 'Validated content.'),
            'excerpt' => (string) ($sampleArticle['excerpt'] ?? 'Summary excerpt'),
            'status' => (string) ($sampleArticle['status'] ?? 'published'),
            'seoTitle' => (string) ($sampleArticle['seoTitle'] ?? 'SEO Title'),
            'seoDescription' => (string) ($sampleArticle['seoDescription'] ?? 'Meta description'),
            'canonicalUrl' => $sampleArticle['canonicalUrl'] ?? 'https://example.com/blog/sample',
            'featuredImageUrl' => $sampleArticle['storedFeaturedImageUrl'] ?? ($sampleArticle['featuredImage']['url'] ?? null),
            'publishedAt' => $sampleArticle['publishedAt'] ?? gmdate('c'),
            'language' => $sampleArticle['language'] ?? 'en',
            'schemaJsonLd' => $sampleArticle['schemaJsonLd'] ?? ['@context' => 'https://schema.org'],
            'authorName' => $sampleArticle['authorName'] ?? 'GrowAImaster Editorial',
            'categoryName' => (!empty($sampleArticle['categories']) && is_array($sampleArticle['categories'])) ? (string) $sampleArticle['categories'][0] : 'Guides',
            'tags' => $sampleArticle['tags'] ?? ['seo', 'growth'],
        ], $sampleArticle);

        $errors = [];
        $warnings = [];
        $requiredMissing = [];
        $typeMismatches = [];
        $fkIssues = [];
        $dryRun = [];
        $mappedTargets = [];

        foreach ($mapping as $cKey => $entry) {
            $tField = is_string($entry) ? $entry : (is_array($entry) ? ($entry['targetField'] ?? null) : null);
            if (!is_string($tField) || $tField === '') continue;
            if (!isset($fieldByName[$tField])) {
                $errors[] = "Mapped target field '{$tField}' does not exist on '{$model['tableName']}'.";
                continue;
            }
            $fDef = $fieldByName[$tField];
            $mappedTargets[$tField] = true;
            $cand = $sample[$cKey] ?? (is_array($entry) ? ($entry['defaultValue'] ?? null) : null);
            if ($cand === null && !array_key_exists($cKey, $sample)) continue;
            if ($cKey === 'contentHtml' && is_string($cand)) $cand = HtmlSanitizer::sanitizeHtml($cand);
            if ($cKey === 'slug' && is_string($cand)) $cand = HtmlSanitizer::sanitizeSlug($cand);
            if ($cKey === 'status' && is_string($cand) && array_key_exists(strtolower($cand), $statusTranslations)) {
                $cand = $statusTranslations[strtolower($cand)];
            }
            if (!empty($fDef['enumValues']) && !in_array((string) $cand, $fDef['enumValues'], true)) {
                $typeMismatches[] = ['targetField' => $tField, 'expectedType' => 'enum', 'actualType' => gettype($cand), 'reason' => "Enum value '{$cand}' not allowed."];
                $errors[] = "Enum value '{$cand}' not allowed for '{$tField}'.";
                continue;
            }
            if ($fDef['dataType'] === 'json' && is_array($cand)) {
                $cand = json_encode($cand, JSON_UNESCAPED_SLASHES);
            }
            $dryRun[$tField] = $cand;
        }

        foreach ($defaultValues as $col => $defVal) {
            if (!isset($fieldByName[$col])) {
                $warnings[] = "Default value references unknown field '{$col}'.";
                continue;
            }
            $mappedTargets[$col] = true;
            if (!array_key_exists($col, $dryRun)) {
                $dryRun[$col] = $defVal;
            }
        }

        foreach (['author', 'category'] as $role) {
            $cfg = $relationshipMapping[$role] ?? null;
            if (is_array($cfg) && ($cfg['strategy'] ?? 'none') !== 'none' && !empty($cfg['foreignKeyField'])) {
                $fkCol = (string) $cfg['foreignKeyField'];
                if (!isset($fieldByName[$fkCol])) {
                    $fkIssues[] = ucfirst($role) . " FK field '{$fkCol}' not found.";
                } else {
                    $mappedTargets[$fkCol] = true;
                    $dryRun[$fkCol] = $cfg['strategy'] === 'fixed_id' ? ($cfg['default' . ucfirst($role) . 'Id'] ?? null) : "<resolved_{$role}_id>";
                }
            }
        }
        if ($fkIssues) {
            $errors = array_merge($errors, $fkIssues);
        }

        foreach ($model['fields'] ?? [] as $f) {
            if (!empty($f['isPrimaryKey']) || !empty($f['nullable']) || !empty($f['hasDefault'])) continue;
            if (!isset($mappedTargets[$f['name']])) {
                if (in_array(strtolower((string) $f['name']), ['created_at', 'updated_at', 'createdat', 'updatedat'], true)) {
                    $dryRun[$f['name']] = gmdate('c');
                    continue;
                }
                $requiredMissing[] = $f['name'];
                $errors[] = "Required column '{$f['name']}' (NOT NULL without default) is unmapped.";
            }
        }

        return [
            'ok' => count($errors) === 0,
            'valid' => count($errors) === 0,
            'targetModel' => $model['name'],
            'schemaVersionHash' => $currHash,
            'driftDetected' => $drift,
            'requiredMissing' => $requiredMissing,
            'typeMismatches' => $typeMismatches,
            'fkIssues' => $fkIssues,
            'errors' => $errors,
            'warnings' => $warnings,
            'dryRunRecord' => $dryRun,
        ];
    }
}
