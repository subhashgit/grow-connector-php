<?php

use GrowAImaster\WebsiteConnector\Laravel\GrowAImasterConnectorController;
use Illuminate\Support\Facades\Route;

foreach (['api/growaimaster/v1', 'api/growwithai/v1'] as $prefix) {
    Route::prefix($prefix)->group(function () {
        Route::get('/', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/health', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/capabilities', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/schema', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/models', [GrowAImasterConnectorController::class, 'handle']);
        Route::post('/mapping/validate', [GrowAImasterConnectorController::class, 'handle']);
        Route::post('/mapping/preview', [GrowAImasterConnectorController::class, 'handle']);
        Route::post('/cache/revalidate', [GrowAImasterConnectorController::class, 'handle']);
        Route::match(['get', 'post'], '/sitemap', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/sitemap/status', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/operations/{operationId}', [GrowAImasterConnectorController::class, 'handle']);
        Route::post('/articles', [GrowAImasterConnectorController::class, 'handle']);
        Route::post('/test-draft', [GrowAImasterConnectorController::class, 'handle']);
        Route::match(['get', 'patch', 'put', 'delete'], '/articles/{externalArticleId}', [GrowAImasterConnectorController::class, 'handle']);
        Route::get('/media/{filename}', [GrowAImasterConnectorController::class, 'handle'])
            ->where('filename', '[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(png|jpe?g|webp)');
    });
}
