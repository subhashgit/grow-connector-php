<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector\Laravel;

use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowWithAI\WebsiteConnector\ConnectorRouter;
use Illuminate\Http\Request;

class GrowWithAiConnectorController
{
    public function __construct(private PdoConnectorStore $store)
    {
    }

    public function handle(Request $request)
    {
        $headers = [];
        foreach ($request->headers->all() as $key => $vals) {
            $headers[$key] = $vals[0] ?? '';
        }
        $res = ConnectorRouter::dispatch(
            $request->method(),
            $request->getRequestUri(),
            $headers,
            (string) $request->getContent(),
            [
                'credentials' => [
                    'siteId' => (string) config('growwithai-connector.site_id'),
                    'keyId' => (string) config('growwithai-connector.key_id'),
                    'signingSecret' => (string) config('growwithai-connector.signing_secret'),
                    'secondaryKeyId' => config('growwithai-connector.secondary_key_id'),
                    'secondarySigningSecret' => config('growwithai-connector.secondary_signing_secret'),
                    'secondaryExpiresAt' => config('growwithai-connector.secondary_expires_at'),
                ],
                'adapter' => $this->store,
                'nonceStore' => $this->store,
                'idempotencyStore' => $this->store,
                'framework' => 'laravel',
                'requireHttps' => (bool) config('growwithai-connector.require_https', true),
                'isHttps' => $request->isSecure(),
            ]
        );
        return response()->json($res['body'], $res['status'], $res['headers']);
    }
}
