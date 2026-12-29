<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Symfony;

/**
 * Symfony Bundle metadata marker class + route registration helper for `/api/growaimaster/v1/*` and `/api/growwithai/v1/*`.
 */
class GrowAImasterConnectorBundle
{
    public static function getRoutePattern(): string
    {
        return '/api/growaimaster/v1/{subpath}';
    }

    /** @return array<int, string> */
    public static function getSupportedRoutePatterns(): array
    {
        return [
            '/api/growaimaster/v1/{subpath}',
            '/api/growwithai/v1/{subpath}',
        ];
    }
}
