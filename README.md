# `growwithai/website-connector` (PHP & Laravel SDK)

Official Composer package implementing **GrowWithAI Website Publishing Protocol v1** (`/api/growwithai/v1`).

## Installation

```bash
composer require growwithai/website-connector
```

Configure these environment variables (generated for you in **GrowWithAI -> Connected Accounts -> Custom Website -> Step 1**):

```env
GROWWITHAI_SITE_ID=your_site_id
GROWWITHAI_KEY_ID=your_key_id
GROWWITHAI_SIGNING_SECRET=your_signing_secret
SITE_URL=https://yourdomain.com
```

---

## 1. Laravel (Auto-Discovered Zero-Boilerplate Setup)

`GrowWithAiConnectorServiceProvider` is auto-discovered via Composer.

1. Run the connector migration (creates only `gwa_nonces` and `gwa_idempotency` unless you want `PdoConnectorStore` to manage articles too):

```bash
php artisan migrate
```

2. Add the four `GROWWITHAI_*` / `APP_URL` variables to Laravel's `.env`.

All Protocol v1 endpoints are automatically mounted under `/api/growwithai/v1/*`:
- `GET /api/growwithai/v1/health`
- `GET /api/growwithai/v1/capabilities`
- `POST /api/growwithai/v1/articles`
- `POST /api/growwithai/v1/test-draft`
- `GET|PATCH|PUT|DELETE /api/growwithai/v1/articles/{externalArticleId}`
- `GET /api/growwithai/v1/media/{filename}`

Optionally publish config if customizing Eloquent storage:

```bash
php artisan vendor:publish --tag=growwithai-connector-config
```

---

## 2. Custom PHP Application (2-Line Endpoint Handler)

Route `/api/growwithai/v1/*` requests to a PHP entrypoint using `GrowWithAiConnector::handleFromEnv()`:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

\GrowWithAI\WebsiteConnector\GrowWithAiConnector::handleFromEnv();
```

Render published articles on your site using:

```php
$posts = \GrowWithAI\WebsiteConnector\GrowWithAiConnector::listPublishedArticles();
$post  = \GrowWithAI\WebsiteConnector\GrowWithAiConnector::getPublishedArticleBySlug($slug);
```

Run secret-safe diagnostics:

```php
php -r 'require "vendor/autoload.php"; echo json_encode(\GrowWithAI\WebsiteConnector\GrowWithAiConnector::doctor(), JSON_PRETTY_PRINT) . "\n";'
```

## Security Model

- Missing server credentials return `HTTP 503 CREDENTIALS_NOT_CONFIGURED` cleanly without crashing.
- HMAC-SHA256 canonical signing (`v1=<hex>`) with 300s timestamp window and persistent PDO nonce replay protection (`409`).
- Idempotency caching across SQLite, MySQL (`INSERT IGNORE`), and PostgreSQL (`ON CONFLICT DO NOTHING`).
- XSS/script sanitization, SSRF image URL checks, and safe raster image serving (`X-Content-Type-Options: nosniff`).
