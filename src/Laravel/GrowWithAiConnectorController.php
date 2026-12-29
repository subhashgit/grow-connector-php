<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector\Laravel;

use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowWithAI\WebsiteConnector\CanonicalSigner;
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
                'credentials' => CanonicalSigner::credentialsFromEnv([
                    'GROWWITHAI_SITE_ID' => (string) config('growwithai-connector.site_id'),
                    'GROWWITHAI_KEY_ID' => (string) config('growwithai-connector.key_id'),
                    'GROWWITHAI_SIGNING_SECRET' => (string) config('growwithai-connector.signing_secret'),
                    'GROWWITHAI_SECONDARY_KEY_ID' => config('growwithai-connector.secondary_key_id'),
                    'GROWWITHAI_SECONDARY_SIGNING_SECRET' => config('growwithai-connector.secondary_signing_secret'),
                    'GROWWITHAI_SECONDARY_EXPIRES_AT' => config('growwithai-connector.secondary_expires_at'),
                ]),
                'preverifiedAuth' => $request->attributes->get('growwithai_auth'),
                'adapter' => $this->store,
                'nonceStore' => $this->store,
                'idempotencyStore' => $this->store,
                'framework' => 'laravel',
                'requireHttps' => (bool) config('growwithai-connector.require_https', true),
                'isHttps' => $request->isSecure(),
                'mediaPublicServeDir' => $this->store->getMediaOutputDir(),
            ]
        );
        if (!empty($res['isBinary']) && isset($res['rawBody'])) {
            return response($res['rawBody'], $res['status'], $res['headers']);
        }
        return response()->json($res['body'], $res['status'], $res['headers']);
    }
}
