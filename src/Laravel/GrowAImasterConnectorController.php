<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Laravel;

use GrowAImaster\WebsiteConnector\CanonicalSigner;
use GrowAImaster\WebsiteConnector\ConnectorRouter;
use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use Illuminate\Http\Request;

class GrowAImasterConnectorController
{
    public function __construct(
        private DatabaseAdapterInterface $adapter,
        private NonceStoreInterface $nonceStore
    ) {
    }

    public function handle(Request $request)
    {
        $headers = [];
        foreach ($request->headers->all() as $key => $vals) {
            $headers[$key] = $vals[0] ?? '';
        }
        $mediaDir = method_exists($this->adapter, 'getMediaOutputDir')
            ? $this->adapter->getMediaOutputDir()
            : null;
        $cfg = static fn(string $key, mixed $default = null): mixed =>
            config("growaimaster-connector.{$key}") ?: config("growwithai-connector.{$key}", $default);

        $res = ConnectorRouter::dispatch(
            $request->method(),
            $request->getRequestUri(),
            $headers,
            (string) $request->getContent(),
            [
                'credentials' => CanonicalSigner::credentialsFromEnv([
                    'GROWAIMASTER_SITE_ID' => (string) $cfg('site_id', ''),
                    'GROWAIMASTER_KEY_ID' => (string) $cfg('key_id', ''),
                    'GROWAIMASTER_SIGNING_SECRET' => (string) $cfg('signing_secret', ''),
                    'GROWAIMASTER_SECONDARY_KEY_ID' => $cfg('secondary_key_id'),
                    'GROWAIMASTER_SECONDARY_SIGNING_SECRET' => $cfg('secondary_signing_secret'),
                    'GROWAIMASTER_SECONDARY_EXPIRES_AT' => $cfg('secondary_expires_at'),
                ]),
                'preverifiedAuth' => $request->attributes->get('growaimaster_auth') ?? $request->attributes->get('growwithai_auth'),
                'adapter' => $this->adapter,
                'nonceStore' => $this->nonceStore,
                'idempotencyStore' => $this->adapter instanceof IdempotencyStoreInterface ? $this->adapter : null,
                'framework' => 'laravel',
                'requireHttps' => (bool) $cfg('require_https', true),
                'isHttps' => $request->isSecure(),
                'mediaPublicServeDir' => $mediaDir,
            ]
        );
        if (!empty($res['isBinary']) && isset($res['rawBody'])) {
            return response($res['rawBody'], $res['status'], $res['headers']);
        }
        return response()->json($res['body'], $res['status'], $res['headers']);
    }
}
