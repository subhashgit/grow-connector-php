<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector\Laravel;

use Closure;
use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowWithAI\WebsiteConnector\CanonicalSigner;
use GrowWithAI\WebsiteConnector\Exceptions\ConnectorHttpException;
use Illuminate\Http\Request;

class GrowWithAiConnectorMiddleware
{
    public function __construct(private PdoConnectorStore $store)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $headers = [];
        foreach ($request->headers->all() as $key => $vals) {
            $headers[$key] = $vals[0] ?? '';
        }

        try {
            $auth = CanonicalSigner::verifyRequest(
                $request->method(),
                $request->getRequestUri(),
                $headers,
                (string) $request->getContent(),
                [
                    'siteId' => (string) config('growwithai-connector.site_id'),
                    'keyId' => (string) config('growwithai-connector.key_id'),
                    'signingSecret' => (string) config('growwithai-connector.signing_secret'),
                    'secondaryKeyId' => config('growwithai-connector.secondary_key_id'),
                    'secondarySigningSecret' => config('growwithai-connector.secondary_signing_secret'),
                    'secondaryExpiresAt' => config('growwithai-connector.secondary_expires_at'),
                ],
                $this->store,
                (bool) config('growwithai-connector.require_https', true),
                $request->isSecure()
            );
            $request->attributes->set('growwithai_auth', $auth);
            return $next($request);
        } catch (ConnectorHttpException $e) {
            return response()->json([
                'ok' => false,
                'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
            ], $e->statusCode);
        }
    }
}
