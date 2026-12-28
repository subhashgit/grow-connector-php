<?php

declare(strict_types=1);

namespace GrowWithAI\WebsiteConnector\Laravel;

use GrowWithAI\WebsiteConnector\Adapters\PdoConnectorStore;
use Illuminate\Support\ServiceProvider;

class GrowWithAiConnectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/growwithai-connector.php', 'growwithai-connector');

        $this->app->singleton(PdoConnectorStore::class, function ($app) {
            $pdo = $app->make('db')->connection()->getPdo();
            return new PdoConnectorStore(
                $pdo,
                (string) config('growwithai-connector.site_url', config('app.url', 'https://example.com')),
                (string) config('growwithai-connector.blog_base_path', '/blog'),
                config('growwithai-connector.media_output_dir'),
                (string) config('growwithai-connector.media_public_prefix', '/uploads/gwa')
            );
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/routes.php');
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/growwithai-connector.php' => config_path('growwithai-connector.php'),
            ], 'growwithai-connector-config');
        }
    }
}
