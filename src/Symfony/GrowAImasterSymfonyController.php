<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Symfony;

use GrowAImaster\WebsiteConnector\CanonicalSigner;
use GrowAImaster\WebsiteConnector\ConnectorRouter;
use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;

/**
 * Framework-neutral Symfony HttpFoundation controller adapter handling `/api/growaimaster/v1/*`
 * and backward-compatible `/api/growwithai/v1/*`.
 * Inject any `DatabaseAdapterInterface` (e.g. `PdoNativeBlogAdapter`) via Symfony DI.
 */
class GrowAImasterSymfonyController
{
    public function __construct(
        private DatabaseAdapterInterface $adapter,
        private NonceStoreInterface $nonceStore,
        private ?string $mediaPublicServeDir = null
    ) {
    }

    /**
     * Accepts a `Symfony\Component\HttpFoundation\Request`.
     * Returns an array `{ status, headers, body, isBinary?, rawBody? }` or a Symfony `Response` if available.
     *
     * @param object $request
     */
    public function handle(object $request): mixed
    {
        $method = method_exists($request, 'getMethod') ? (string) $request->getMethod() : 'GET';
        $uri = method_exists($request, 'getRequestUri') ? (string) $request->getRequestUri() : '/api/growaimaster/v1/health';
        $rawBody = method_exists($request, 'getContent') ? (string) $request->getContent() : '';
        $isSecure = method_exists($request, 'isSecure') ? (bool) $request->isSecure() : false;

        $headers = [];
        if (isset($request->headers) && method_exists($request->headers, 'all')) {
            foreach ($request->headers->all() as $k => $vals) {
                $headers[(string) $k] = is_array($vals) ? (string) ($vals[0] ?? '') : (string) $vals;
            }
        }

        $envRequireHttps = getenv('GROWAIMASTER_REQUIRE_HTTPS') !== false ? getenv('GROWAIMASTER_REQUIRE_HTTPS') : getenv('GWA_REQUIRE_HTTPS');

        $res = ConnectorRouter::dispatch($method, $uri, $headers, $rawBody, [
            'credentials' => CanonicalSigner::credentialsFromEnv(),
            'adapter' => $this->adapter,
            'nonceStore' => $this->nonceStore,
            'idempotencyStore' => $this->adapter instanceof \GrowAImaster\WebsiteConnector\Contracts\IdempotencyStoreInterface ? $this->adapter : null,
            'framework' => 'symfony',
            'requireHttps' => ($envRequireHttps !== 'false') && (getenv('APP_ENV') === 'prod'),
            'isHttps' => $isSecure,
            'mediaPublicServeDir' => $this->mediaPublicServeDir,
        ]);

        if (class_exists('\\Symfony\\Component\\HttpFoundation\\Response')) {
            $respClass = '\\Symfony\\Component\\HttpFoundation\\Response';
            $content = !empty($res['isBinary']) && isset($res['rawBody'])
                ? $res['rawBody']
                : json_encode($res['body'], JSON_UNESCAPED_SLASHES);
            return new $respClass($content, $res['status'], $res['headers']);
        }

        return $res;
    }
}
