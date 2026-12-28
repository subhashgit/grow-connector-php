# `growwithai/website-connector` (PHP & Laravel SDK)

Official Composer package implementing **GrowWithAI Website Publishing Protocol v1** (`/api/growwithai/v1`).

Supports:
- Generic PHP REST endpoints via `PdoConnectorStore` + `ConnectorRouter::dispatch(...)`
- Laravel applications via `GrowWithAiConnectorServiceProvider` + Eloquent/PDO adapters + connector-owned migrations (`gwa_nonces`, `gwa_idempotency`)

## Generic PHP Usage

```php
require __DIR__ . '/vendor/autoload.php';
$pdo = new PDO('sqlite:' . __DIR__ . '/data/blog.db');
$store = new \GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore($pdo, 'https://example.com');
$res = \GrowWithAI\WebsiteConnector\ConnectorRouter::dispatch(
    $_SERVER['REQUEST_METHOD'],
    $_SERVER['REQUEST_URI'],
    getallheaders(),
    file_get_contents('php://input'),
    [
        'credentials' => [
            'siteId' => getenv('GROWWITHAI_SITE_ID'),
            'keyId' => getenv('GROWWITHAI_KEY_ID'),
            'signingSecret' => getenv('GROWWITHAI_SIGNING_SECRET'),
        ],
        'adapter' => $store,
        'nonceStore' => $store,
        'framework' => 'php',
    ]
);
http_response_code($res['status']);
foreach ($res['headers'] as $k => $v) header("$k: $v");
echo json_encode($res['body']);
```
