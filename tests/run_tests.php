<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use GrowWithAI\WebsiteConnector\Adapters\LaravelEloquentAdapter;
use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowWithAI\WebsiteConnector\Adapters\PdoNativeBlogAdapter;
use GrowWithAI\WebsiteConnector\CanonicalSigner;
use GrowWithAI\WebsiteConnector\ConnectorRouter;
use GrowWithAI\WebsiteConnector\GrowWithAiConnector;
use GrowWithAI\WebsiteConnector\MediaDownloader;
use GrowWithAI\WebsiteConnector\Symfony\GrowWithAiConnectorBundle;
use GrowWithAI\WebsiteConnector\Symfony\GrowWithAiSymfonyController;

$monorepoVectorsPath = __DIR__ . '/../../website-connector-protocol/vectors/protocol-v1-vectors.json';
$vectorsPath = is_file($monorepoVectorsPath)
    ? $monorepoVectorsPath
    : __DIR__ . '/fixtures/protocol-v1-vectors.json';
$vectors = json_decode((string) file_get_contents($vectorsPath), true, 512, JSON_THROW_ON_ERROR);

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$pdo = new PDO('sqlite::memory:');
$imgDir = sys_get_temp_dir() . '/gwa-php-test-' . bin2hex(random_bytes(4));
$store = new PdoConnectorStore($pdo, 'https://php-staging.example.com', '/blog', $imgDir, '/uploads/gwa');

$creds = [
    'siteId' => $vectors['credentials']['siteId'],
    'keyId' => $vectors['credentials']['keyId'],
    'signingSecret' => $vectors['credentials']['signingSecret'],
    'secondaryKeyId' => $vectors['credentials']['secondaryKeyId'],
    'secondarySigningSecret' => $vectors['credentials']['secondarySigningSecret'],
    'revokedKeyIds' => ['gwa_key_revoked_999'],
];

$fixedNow = (int) $vectors['fixedNowTimestamp'];

assertTrue(CanonicalSigner::SDK_VERSION === '2.0.0', 'PHP SDK_VERSION must be 2.0.0');
assertTrue(CanonicalSigner::PROTOCOL_VERSION === '1.0', 'PHP PROTOCOL_VERSION must be 1.0');

// 0. Unconfigured credentials must fail cleanly with HTTP 503 CREDENTIALS_NOT_CONFIGURED
$unconfiguredRes = ConnectorRouter::dispatch('GET', '/api/growwithai/v1/health', [], '', [
    'credentials' => ['siteId' => '', 'keyId' => '', 'signingSecret' => ''],
    'adapter' => $store,
    'nonceStore' => $store,
    'framework' => 'php-test',
    'requireHttps' => false,
]);
assertTrue(
    $unconfiguredRes['status'] === 503
        && ($unconfiguredRes['body']['error']['code'] ?? null) === 'CREDENTIALS_NOT_CONFIGURED'
        && ($unconfiguredRes['body']['authenticationReady'] ?? true) === false,
    'Missing server credentials must return HTTP 503 CREDENTIALS_NOT_CONFIGURED'
);

// 1. Validate canonical test vectors byte-for-byte
foreach ($vectors['validCases'] as $idx => $vc) {
    $actualCanonical = CanonicalSigner::buildCanonicalString(
        $vc['method'],
        $vc['path'],
        $vc['timestamp'],
        $vc['nonce'],
        $vc['contentSha256'],
        $vc['idempotencyKey']
    );
    assertTrue($actualCanonical === $vc['canonicalString'], "Vector #{$idx} canonical mismatch");
    $sec = $vc['keyId'] === $creds['secondaryKeyId'] ? $creds['secondarySigningSecret'] : $creds['signingSecret'];
    $signed = CanonicalSigner::signRequest(
        $vc['method'],
        $vc['path'],
        $vc['siteId'],
        $vc['keyId'],
        $sec,
        $vc['rawBody'],
        $vc['idempotencyKey'],
        (int) $vc['timestamp'],
        $vc['nonce']
    );
    assertTrue($signed['X-GWA-Signature'] === $vc['expectedSignature'], "Vector #{$idx} HMAC mismatch");

    $res = ConnectorRouter::dispatch($vc['method'], $vc['path'], $signed, $vc['rawBody'], [
        'credentials' => $creds,
        'adapter' => $store,
        'nonceStore' => $store,
        'framework' => 'php-test',
        'requireHttps' => false,
        'nowSec' => $fixedNow,
    ]);
    assertTrue(in_array($res['status'], [200, 201], true), "Vector #{$idx} HTTP status {$res['status']}");
}

// 2. Replay attack must fail 409
$first = $vectors['validCases'][0];
$firstHeaders = [
    'X-GWA-Site-ID' => $first['siteId'],
    'X-GWA-Key-ID' => $first['keyId'],
    'X-GWA-Timestamp' => (string) $first['timestamp'],
    'X-GWA-Nonce' => $first['nonce'],
    'X-GWA-Content-SHA256' => $first['contentSha256'],
    'X-GWA-Signature' => $first['expectedSignature'],
];
$replayRes = ConnectorRouter::dispatch($first['method'], $first['path'], $firstHeaders, $first['rawBody'], [
    'credentials' => $creds,
    'adapter' => $store,
    'nonceStore' => $store,
    'requireHttps' => false,
    'nowSec' => $fixedNow,
]);
assertTrue($replayRes['status'] === 409, 'Nonce replay must return HTTP 409');

// 3. Invalid cases from shared vector suite
foreach ($vectors['invalidCases'] as $ic) {
    $c = $ic['case'];
    $hdrs = [
        'X-GWA-Site-ID' => $c['siteId'],
        'X-GWA-Key-ID' => $c['keyId'],
        'X-GWA-Timestamp' => (string) $c['timestamp'],
        'X-GWA-Nonce' => $c['nonce'],
        'X-GWA-Content-SHA256' => $c['contentSha256'],
        'X-GWA-Signature' => $c['expectedSignature'],
    ];
    if (!empty($c['idempotencyKey'])) {
        $hdrs['Idempotency-Key'] = $c['idempotencyKey'];
    }
    $r = ConnectorRouter::dispatch($c['method'], $c['path'], $hdrs, $c['rawBody'], [
        'credentials' => $creds,
        'adapter' => $store,
        'nonceStore' => $store,
        'requireHttps' => false,
        'nowSec' => $fixedNow,
    ]);
    assertTrue($r['status'] === 401, "Invalid case {$ic['name']} must return HTTP 401, got {$r['status']}");
}

// 4. Duplicate idempotency + XSS sanitization + featured image + GET lookup
$tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=');
$artPayload = json_encode([
    'externalArticleId' => 'php-ext-art-99',
    'title' => 'PHP Connector Image & XSS Test',
    'slug' => 'php-connector-image-test',
    'contentHtml' => '<p>Body</p><script>evil()</script><iframe src="https://evil.example"></iframe>',
    'featuredImage' => ['url' => 'https://cdn.example.com/cover.png', 'altText' => 'Cover'],
    'categories' => ['Tech'],
    'tags' => ['php'],
    'status' => 'published',
], JSON_THROW_ON_ERROR);
$postHeaders = CanonicalSigner::signRequest('POST', '/api/growwithai/v1/articles', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $artPayload, 'idem-php-99', $fixedNow, 'nonce_php_99_a');
$res1 = ConnectorRouter::dispatch('POST', '/api/growwithai/v1/articles', $postHeaders, $artPayload, [
    'credentials' => $creds,
    'adapter' => $store,
    'nonceStore' => $store,
    'requireHttps' => false,
    'nowSec' => $fixedNow,
    'customMediaFetcher' => static fn(string $u): array => ['bytes' => $tinyPng, 'mimeType' => 'image/png'],
]);
assertTrue($res1['status'] === 201 && !empty($res1['body']['featuredImageUrl']), 'PHP create with featured image failed');

$stored = $store->findArticleByExternalId('php-ext-art-99');
assertTrue($stored !== null && !str_contains($stored['contentHtml'], '<script') && !str_contains($stored['contentHtml'], '<iframe'), 'PHP HTML sanitizer failed');

$postHeaders2 = CanonicalSigner::signRequest('POST', '/api/growwithai/v1/articles', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $artPayload, 'idem-php-99', $fixedNow, 'nonce_php_99_b');
$resDup = ConnectorRouter::dispatch('POST', '/api/growwithai/v1/articles', $postHeaders2, $artPayload, [
    'credentials' => $creds,
    'adapter' => $store,
    'nonceStore' => $store,
    'requireHttps' => false,
    'nowSec' => $fixedNow,
]);
assertTrue($resDup['body']['deduplicated'] === true && $resDup['body']['customerArticleId'] === $res1['body']['customerArticleId'], 'PHP idempotency deduplication failed');

// 5. SSRF metadata IP block
$ssrfBlocked = false;
try {
    MediaDownloader::assertSafePublicUrl('http://169.254.169.254/latest/meta-data');
} catch (\Throwable) {
    $ssrfBlocked = true;
}
assertTrue($ssrfBlocked, 'SSRF metadata IP must be blocked');

array_map('unlink', glob($imgDir . '/*') ?: []);
@rmdir($imgDir);

// 6. v1.1.0 Media serving, traversal protection, PUT & DELETE, LaravelEloquentAdapter & GrowWithAiConnector zero-config
$v11Dir = sys_get_temp_dir() . '/gwa-php-v11-' . bin2hex(random_bytes(4));
$v11Db = $v11Dir . '/connector.sqlite';
$v11Media = $v11Dir . '/media';
mkdir($v11Media, 0775, true);

$envMap = [
    'GROWWITHAI_SITE_ID' => $creds['siteId'],
    'GROWWITHAI_KEY_ID' => $creds['keyId'],
    'GROWWITHAI_SIGNING_SECRET' => $creds['signingSecret'],
    'GROWWITHAI_SQLITE_PATH' => $v11Db,
    'GROWWITHAI_MEDIA_DIR' => $v11Media,
    'GWA_REQUIRE_HTTPS' => 'false',
    'SITE_URL' => 'https://php-v11.example.com',
];

$artCreate = json_encode([
    'externalArticleId' => 'php-crud-1',
    'title' => 'Zero Config PHP Article',
    'slug' => 'zero-config-php-article',
    'contentHtml' => '<p>Clean PHP</p>',
    'featuredImage' => ['url' => 'https://cdn.example.com/banner.png', 'altText' => 'Banner'],
    'status' => 'published',
], JSON_THROW_ON_ERROR);

$createRes = GrowWithAiConnector::dispatchFromGlobals([
    'env' => $envMap,
    'dbPath' => $v11Db,
    'mediaDir' => $v11Media,
    'siteUrl' => 'https://php-v11.example.com',
    'method' => 'POST',
    'requestUri' => '/api/growwithai/v1/articles',
    'headers' => CanonicalSigner::signRequest('POST', '/api/growwithai/v1/articles', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $artCreate, 'idem-php-crud-1', $fixedNow, 'nonce_php_crud_1'),
    'rawBody' => $artCreate,
    'requireHttps' => false,
    'nowSec' => $fixedNow,
    'customMediaFetcher' => static fn(string $u): array => ['bytes' => $tinyPng, 'mimeType' => 'image/png'],
]);
assertTrue($createRes['status'] === 201 && !empty($createRes['body']['featuredImageUrl']), 'Zero-config GrowWithAiConnector create failed');

$imgFile = basename((string) parse_url((string) $createRes['body']['featuredImageUrl'], PHP_URL_PATH));
$mediaRes = GrowWithAiConnector::dispatchFromGlobals([
    'env' => $envMap,
    'dbPath' => $v11Db,
    'mediaDir' => $v11Media,
    'siteUrl' => 'https://php-v11.example.com',
    'method' => 'GET',
    'requestUri' => "/api/growwithai/v1/media/{$imgFile}",
    'headers' => [],
    'requireHttps' => false,
]);
assertTrue(
    $mediaRes['status'] === 200
        && !empty($mediaRes['isBinary'])
        && ($mediaRes['rawBody'] ?? '') === $tinyPng
        && ($mediaRes['headers']['X-Content-Type-Options'] ?? '') === 'nosniff',
    'Safe /media/{filename} binary serving failed'
);

$travRes = GrowWithAiConnector::dispatchFromGlobals([
    'env' => $envMap,
    'dbPath' => $v11Db,
    'mediaDir' => $v11Media,
    'method' => 'GET',
    'requestUri' => '/api/growwithai/v1/media/..%2Fconnector.sqlite',
    'headers' => [],
    'requireHttps' => false,
]);
assertTrue(in_array($travRes['status'], [401, 404], true), 'Path traversal must be rejected');

$putPayload = json_encode(['title' => 'Updated via PUT', 'status' => 'published'], JSON_THROW_ON_ERROR);
$putRes = GrowWithAiConnector::dispatchFromGlobals([
    'env' => $envMap,
    'dbPath' => $v11Db,
    'mediaDir' => $v11Media,
    'siteUrl' => 'https://php-v11.example.com',
    'method' => 'PUT',
    'requestUri' => '/api/growwithai/v1/articles/php-crud-1',
    'headers' => CanonicalSigner::signRequest('PUT', '/api/growwithai/v1/articles/php-crud-1', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $putPayload, '', $fixedNow, 'nonce_php_crud_2'),
    'rawBody' => $putPayload,
    'requireHttps' => false,
    'nowSec' => $fixedNow,
]);
assertTrue($putRes['status'] === 200, 'PUT /articles/{id} failed');
$published = GrowWithAiConnector::getPublishedArticleBySlug('zero-config-php-article', 'https://php-v11.example.com', ['dbPath' => $v11Db, 'mediaDir' => $v11Media]);
assertTrue($published !== null && $published['title'] === 'Updated via PUT', 'Published slug lookup after PUT failed');

$delRes = GrowWithAiConnector::dispatchFromGlobals([
    'env' => $envMap,
    'dbPath' => $v11Db,
    'mediaDir' => $v11Media,
    'siteUrl' => 'https://php-v11.example.com',
    'method' => 'DELETE',
    'requestUri' => '/api/growwithai/v1/articles/php-crud-1',
    'headers' => CanonicalSigner::signRequest('DELETE', '/api/growwithai/v1/articles/php-crud-1', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], '', '', $fixedNow, 'nonce_php_crud_3'),
    'rawBody' => '',
    'requireHttps' => false,
    'nowSec' => $fixedNow,
]);
assertTrue($delRes['status'] === 200 && ($delRes['body']['deleted'] ?? false) === true, 'DELETE /articles/{id} failed');
assertTrue(GrowWithAiConnector::listPublishedArticles('https://php-v11.example.com', ['dbPath' => $v11Db, 'mediaDir' => $v11Media]) === [], 'Deleted article still present');

// LaravelEloquentAdapter without delete -> 501; with delete -> 200
$eloquentNoDel = new LaravelEloquentAdapter(
    new PDO('sqlite::memory:'),
    'https://laravel-test.example.com',
    static fn(string $id): ?array => null,
    static fn(array $a): array => $a,
    static fn(string $id, array $p): ?array => null
);
$eloquentDelRes = ConnectorRouter::dispatch(
    'DELETE',
    '/api/growwithai/v1/articles/missing-del',
    CanonicalSigner::signRequest('DELETE', '/api/growwithai/v1/articles/missing-del', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], '', '', $fixedNow, 'nonce_php_el_1'),
    '',
    ['credentials' => $creds, 'adapter' => $eloquentNoDel, 'nonceStore' => $eloquentNoDel, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue($eloquentDelRes['status'] === 501, 'LaravelEloquentAdapter without delete callback must return 501 NOT_SUPPORTED');

$eloquentWithDel = new LaravelEloquentAdapter(
    new PDO('sqlite::memory:'),
    'https://laravel-test.example.com',
    static fn(string $id): ?array => null,
    static fn(array $a): array => $a,
    static fn(string $id, array $p): ?array => null,
    null,
    static fn(string $id): bool => $id === 'el-1'
);
$eloquentOkRes = ConnectorRouter::dispatch(
    'DELETE',
    '/api/growwithai/v1/articles/el-1',
    CanonicalSigner::signRequest('DELETE', '/api/growwithai/v1/articles/el-1', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], '', '', $fixedNow, 'nonce_php_el_2'),
    '',
    ['credentials' => $creds, 'adapter' => $eloquentWithDel, 'nonceStore' => $eloquentWithDel, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue($eloquentOkRes['status'] === 200 && ($eloquentOkRes['body']['deleted'] ?? false) === true, 'LaravelEloquentAdapter delete callback failed');

$doc = GrowWithAiConnector::doctor($envMap);
assertTrue($doc['ok'] === true && !str_contains(json_encode($doc), $creds['signingSecret']), 'Doctor must succeed and never leak signing secret');

// Native PDO blog schema discovery, non-standard fields, FK relationships & required field guard
$nativePdo = new PDO('sqlite::memory:');
$nativePdo->exec("
    PRAGMA foreign_keys = ON;
    CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, full_name TEXT NOT NULL, email TEXT NOT NULL UNIQUE);
    CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE);
    CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, slug TEXT NOT NULL UNIQUE);
    CREATE TABLE journal_posts (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        headline TEXT NOT NULL,
        url_slug TEXT NOT NULL UNIQUE,
        body_html TEXT NOT NULL,
        summary TEXT,
        is_published INTEGER NOT NULL DEFAULT 0,
        required_channel_code TEXT NOT NULL,
        author_id INTEGER REFERENCES authors(id),
        category_id INTEGER REFERENCES categories(id)
    );
    CREATE TABLE post_tags (
        post_id INTEGER NOT NULL REFERENCES journal_posts(id) ON DELETE CASCADE,
        tag_id INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
        PRIMARY KEY (post_id, tag_id)
    );
");
$nativeAdapter = new PdoNativeBlogAdapter($nativePdo, 'https://php-native.example.com', '/journal');
$schemaRes = ConnectorRouter::dispatch(
    'GET',
    '/api/growwithai/v1/schema',
    CanonicalSigner::signRequest('GET', '/api/growwithai/v1/schema', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], '', '', $fixedNow, 'nonce_php_schema_1'),
    '',
    ['credentials' => $creds, 'adapter' => $nativeAdapter, 'nonceStore' => $nativeAdapter, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue($schemaRes['status'] === 200 && ($schemaRes['body']['recommendedModel'] ?? null) === 'journal_posts', 'PDO native schema discovery must recommend journal_posts');

$badValRaw = json_encode(['targetModel' => 'journal_posts', 'mapping' => $schemaRes['body']['suggestedMapping']['fields']], JSON_THROW_ON_ERROR);
$badValRes = ConnectorRouter::dispatch(
    'POST',
    '/api/growwithai/v1/mapping/validate',
    CanonicalSigner::signRequest('POST', '/api/growwithai/v1/mapping/validate', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $badValRaw, '', $fixedNow, 'nonce_php_val_bad_1'),
    $badValRaw,
    ['credentials' => $creds, 'adapter' => $nativeAdapter, 'nonceStore' => $nativeAdapter, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue($badValRes['status'] === 422 && in_array('required_channel_code', $badValRes['body']['requiredMissing'] ?? [], true), 'Validation must block missing required_channel_code');

$fullMap = $schemaRes['body']['suggestedMapping'];
$fullMap['defaultValues'] = ['required_channel_code' => 'NEWSROOM-01'];
$fullMap['relationshipMapping'] = [
    'author' => ['strategy' => 'lookup_or_create', 'targetTable' => 'authors', 'foreignKeyField' => 'author_id', 'matchField' => 'email', 'defaultAuthorName' => 'Elena Patel', 'defaultAuthorEmail' => 'elena@example.com'],
    'category' => ['strategy' => 'lookup_or_create', 'targetTable' => 'categories', 'foreignKeyField' => 'category_id', 'matchField' => 'slug', 'defaultCategoryName' => 'Architecture'],
    'tags' => ['strategy' => 'many_to_many', 'joinTable' => 'post_tags', 'targetTable' => 'tags', 'localKey' => 'post_id', 'foreignKey' => 'tag_id'],
];
$natPubRaw = json_encode([
    'externalArticleId' => 'php-nat-001',
    'title' => 'PHP Native Database Article',
    'slug' => 'php-native-database-article',
    'contentHtml' => '<h2>PHP Native</h2><p>Clean DB record</p><script>xss()</script>',
    'status' => 'published',
    'tags' => ['PHP', 'Laravel', 'Symfony'],
    'nativeMapping' => $fullMap,
], JSON_THROW_ON_ERROR);
$natPubRes = ConnectorRouter::dispatch(
    'POST',
    '/api/growwithai/v1/articles',
    CanonicalSigner::signRequest('POST', '/api/growwithai/v1/articles', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], $natPubRaw, 'idem-php-nat-1', $fixedNow, 'nonce_php_nat_1'),
    $natPubRaw,
    ['credentials' => $creds, 'adapter' => $nativeAdapter, 'nonceStore' => $nativeAdapter, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue($natPubRes['status'] === 201 && ($natPubRes['body']['status'] ?? '') === 'published', 'PDO native publish failed');
$natRow = $nativePdo->query("SELECT headline, body_html, is_published, required_channel_code, author_id, category_id FROM journal_posts")->fetch(PDO::FETCH_ASSOC);
assertTrue(is_array($natRow) && $natRow['headline'] === 'PHP Native Database Article' && !str_contains($natRow['body_html'], '<script>') && (int) $natRow['is_published'] === 1 && $natRow['required_channel_code'] === 'NEWSROOM-01', 'Native DB table row verification failed');
assertTrue((int) $nativePdo->query('SELECT count(*) FROM post_tags')->fetchColumn() === 3, 'M2M tags must persist cleanly');

// Verify canonical GrowAImaster namespace identity alongside legacy GrowWithAI autoload compatibility
assertTrue(class_exists(\GrowAImaster\WebsiteConnector\GrowAImasterConnector::class), 'GrowAImasterConnector must exist');
assertTrue(
    (new ReflectionClass(GrowWithAiConnector::class))->getName() === \GrowAImaster\WebsiteConnector\GrowAImasterConnector::class,
    'Legacy GrowWithAiConnector alias must resolve to GrowAImasterConnector'
);
assertTrue(GrowWithAiConnector::doctor(['GROWWITHAI_SITE_ID' => 's1', 'GROWWITHAI_KEY_ID' => 'k1', 'GROWWITHAI_SIGNING_SECRET' => 'sec1'])['ok'] === true, 'Legacy static call failed');
assertTrue(str_contains(\GrowAImaster\WebsiteConnector\Symfony\GrowAImasterConnectorBundle::getRoutePattern(), '/api/growaimaster/v1/'), 'Canonical Symfony route mismatch');
assertTrue(in_array('/api/growwithai/v1/{subpath}', \GrowAImaster\WebsiteConnector\Symfony\GrowAImasterConnectorBundle::getSupportedRoutePatterns(), true), 'Legacy Symfony compat route must remain registered');
$symCtrl = new GrowWithAiSymfonyController($nativeAdapter, $nativeAdapter);
assertTrue($symCtrl instanceof \GrowAImaster\WebsiteConnector\Symfony\GrowAImasterSymfonyController, 'Legacy Symfony controller alias must instantiate canonical class');

// Verify new /api/growaimaster/v1/* endpoint + GROWAIMASTER_* env credentials cleanly alongside legacy /api/growwithai/v1/*
$newEnv = [
    'GROWAIMASTER_SITE_ID' => $creds['siteId'],
    'GROWAIMASTER_KEY_ID' => $creds['keyId'],
    'GROWAIMASTER_SIGNING_SECRET' => $creds['signingSecret'],
];
$newDoc = \GrowAImaster\WebsiteConnector\GrowAImasterConnector::doctor($newEnv);
assertTrue($newDoc['ok'] === true && $newDoc['sdk'] === 'growaimaster/website-connector', 'Doctor report failed for GROWAIMASTER_*');
$newHealth = ConnectorRouter::dispatch(
    'GET',
    '/api/growaimaster/v1/health',
    CanonicalSigner::signRequest('GET', '/api/growaimaster/v1/health', $creds['siteId'], $creds['keyId'], $creds['signingSecret'], '', '', $fixedNow, 'nonce_php_master_h1'),
    '',
    ['credentials' => CanonicalSigner::credentialsFromEnv($newEnv), 'adapter' => $nativeAdapter, 'nonceStore' => $nativeAdapter, 'requireHttps' => false, 'nowSec' => $fixedNow]
);
assertTrue(
    $newHealth['status'] === 200 && ($newHealth['body']['connector'] ?? '') === 'growaimaster-website-connector',
    'New /api/growaimaster/v1/health check failed'
);

array_map('unlink', glob($v11Media . '/*') ?: []);
@rmdir($v11Media);
@unlink($v11Db);
@rmdir(dirname($v11Db));

echo "PHP_CONNECTOR_TESTS_PASSED\n";
