<?php

declare(strict_types=1);

namespace GrowAImaster\WebsiteConnector\Laravel;

use GrowAImaster\WebsiteConnector\Adapters\PdoConnectorStore;
use GrowAImaster\WebsiteConnector\Adapters\PdoNativeBlogAdapter;
use GrowAImaster\WebsiteConnector\Contracts\DatabaseAdapterInterface;
use GrowAImaster\WebsiteConnector\Contracts\NonceStoreInterface;
use Illuminate\Support\ServiceProvider;

class GrowAImasterConnectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/growaimaster-connector.php', 'growaimaster-connector');
        $this->mergeConfigFrom(__DIR__ . '/../../config/growwithai-connector.php', 'growwithai-connector');

        $cfg = static function (string $key, mixed $default = null): mixed {
            $v = config("growaimaster-connector.{$key}");
            if ($v !== null && $v !== '') {
                return $v;
            }
            $legacy = config("growwithai-connector.{$key}");
            return ($legacy !== null && $legacy !== '') ? $legacy : $default;
        };

        $this->app->singleton(PdoNativeBlogAdapter::class, function ($app) use ($cfg) {
            $pdo = $app->make('db')->connection()->getPdo();
            return new PdoNativeBlogAdapter(
                $pdo,
                (string) $cfg('site_url', config('app.url', 'https://example.com')),
                (string) $cfg('blog_base_path', '/blog'),
                $cfg('media_output_dir'),
                (string) $cfg('media_public_prefix', '/api/growaimaster/v1/media')
            );
        });

        $this->app->singleton(PdoConnectorStore::class, function ($app) use ($cfg) {
            $pdo = $app->make('db')->connection()->getPdo();
            return new PdoConnectorStore(
                $pdo,
                (string) $cfg('site_url', config('app.url', 'https://example.com')),
                (string) $cfg('blog_base_path', '/blog'),
                $cfg('media_output_dir'),
                (string) $cfg('media_public_prefix', '/uploads/gwa')
            );
        });

        $this->app->bind(DatabaseAdapterInterface::class, function ($app) use ($cfg) {
            $mode = (string) $cfg('storage_mode', 'native');
            return $mode === 'connector_fallback'
                ? $app->make(PdoConnectorStore::class)
                : $app->make(PdoNativeBlogAdapter::class);
        });

        $this->app->bind(NonceStoreInterface::class, function ($app) {
            return $app->make(DatabaseAdapterInterface::class);
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/growaimaster-connector.php' => config_path('growaimaster-connector.php'),
            ], 'growaimaster-connector-config');
            $this->publishes([
                __DIR__ . '/../../config/growwithai-connector.php' => config_path('growwithai-connector.php'),
            ], 'growwithai-connector-config');
        }
    }
}
