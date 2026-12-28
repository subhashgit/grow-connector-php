<?php

use GrowWithAI\WebsiteConnector\Laravel\GrowWithAiConnectorController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/growwithai/v1')->group(function () {
    Route::get('/health', [GrowWithAiConnectorController::class, 'handle']);
    Route::get('/capabilities', [GrowWithAiConnectorController::class, 'handle']);
    Route::post('/articles', [GrowWithAiConnectorController::class, 'handle']);
    Route::post('/test-draft', [GrowWithAiConnectorController::class, 'handle']);
    Route::match(['get', 'patch'], '/articles/{externalArticleId}', [GrowWithAiConnectorController::class, 'handle']);
});
