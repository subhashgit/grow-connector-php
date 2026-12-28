<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowWithAI\WebsiteConnector\CanonicalSigner;
use GrowWithAI\WebsiteConnector\ConnectorRouter;
use GrowWithAI\WebsiteConnector\MediaDownloader;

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

echo "PHP_CONNECTOR_TESTS_PASSED\n";
