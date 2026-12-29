<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Laravel;

use Closure;
use GrowAImaster\WebsiteConnector\CanonicalSigner;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use GrowAImaster\WebsiteConnector\Exceptions\ConnectorHttpException;
use Illuminate\Http\Request;

class GrowAImasterConnectorMiddleware
{
    public function __construct(private NonceStoreInterface $nonceStore)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        $pathInfo = '/' . ltrim((string) $request->getPathInfo(), '/');
        if (
            $request->isMethod('GET')
            && preg_match('#/api/(?:growaimaster|growwithai)/v1/media/[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(png|jpe?g|webp)$#i', $pathInfo)
        ) {
            return $next($request);
        }

        $headers = [];
        foreach ($request->headers->all() as $key => $vals) {
            $headers[$key] = $vals[0] ?? '';
        }

        $cfg = static fn(string $key, mixed $default = null): mixed =>
            config("growaimaster-connector.{$key}") ?: config("growwithai-connector.{$key}", $default);

        try {
            $auth = CanonicalSigner::verifyRequest(
                $request->method(),
                $request->getRequestUri(),
                $headers,
                (string) $request->getContent(),
                [
                    'siteId' => (string) $cfg('site_id', ''),
                    'keyId' => (string) $cfg('key_id', ''),
                    'signingSecret' => (string) $cfg('signing_secret', ''),
                    'secondaryKeyId' => $cfg('secondary_key_id'),
                    'secondarySigningSecret' => $cfg('secondary_signing_secret'),
                    'secondaryExpiresAt' => $cfg('secondary_expires_at'),
                ],
                $this->nonceStore,
                (bool) $cfg('require_https', true),
                $request->isSecure()
            );
            $request->attributes->set('growaimaster_auth', $auth);
            $request->attributes->set('growwithai_auth', $auth);
            return $next($request);
        } catch (ConnectorHttpException $e) {
            $respHeaders = [
                'X-GWA-Protocol-Version' => CanonicalSigner::PROTOCOL_VERSION,
                'X-GWA-SDK-Version' => CanonicalSigner::SDK_VERSION,
            ];
            if ($e->errorCode === 'CREDENTIALS_NOT_CONFIGURED') {
                return response()->json([
                    'ok' => false,
                    'status' => 'unconfigured',
                    'connector' => 'growaimaster-website-connector',
                    'connectorVersion' => CanonicalSigner::SDK_VERSION,
                    'protocolVersion' => CanonicalSigner::PROTOCOL_VERSION,
                    'authenticationReady' => false,
                    'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
                ], 503, $respHeaders);
            }
            return response()->json([
                'ok' => false,
                'error' => ['code' => $e->errorCode, 'message' => $e->getMessage()],
            ], $e->statusCode, $respHeaders);
        }
    }
}
