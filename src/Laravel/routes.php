<?php

use GrowWithAI\WebsiteConnector\Laravel\GrowWithAiConnectorController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/growwithai/v1')->group(function () {
    Route::get('/', [GrowWithAiConnectorController::class, 'handle']);
    Route::get('/health', [GrowWithAiConnectorController::class, 'handle']);
    Route::get('/capabilities', [GrowWithAiConnectorController::class, 'handle']);
    Route::post('/articles', [GrowWithAiConnectorController::class, 'handle']);
    Route::post('/test-draft', [GrowWithAiConnectorController::class, 'handle']);
    Route::match(['get', 'patch', 'put', 'delete'], '/articles/{externalArticleId}', [GrowWithAiConnectorController::class, 'handle']);
    Route::get('/media/{filename}', [GrowWithAiConnectorController::class, 'handle'])
        ->where('filename', '[A-Za-z0-9][A-Za-z0-9._-]{0,140}\.(png|jpe?g|webp)');
});
