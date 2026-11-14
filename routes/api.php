<?php

use App\Http\Controllers\Api\Mobile\MobileAuthController;
use App\Http\Controllers\Api\Mobile\MobileConversationController;
use App\Http\Controllers\Api\PlatformProvisioningController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\EmbeddedSessionController;
use App\Http\Controllers\IntegrationCommandController;
use Illuminate\Support\Facades\Route;

Route::prefix('platform/v1/provision')->middleware(['throttle:60,1', 'canonical.technical'])->group(function () {
    Route::post('/', [PlatformProvisioningController::class, 'provision']);
    Route::get('/status', [PlatformProvisioningController::class, 'status']);
});
Route::post('platform/v1/sync', [PlatformProvisioningController::class, 'sync'])->middleware(['throttle:60,1', 'canonical.technical']);

Route::prefix('v1/integrations')->middleware(['throttle:60,1', 'integration'])->group(function () {
    Route::get('/capabilities', [IntegrationCommandController::class, 'capabilities']);
    Route::get('/conversations/{conversation}', [IntegrationCommandController::class, 'conversation']);
    Route::get('/conversations/{conversation}/messages', [IntegrationCommandController::class, 'messages']);
    Route::post('/commands', [IntegrationCommandController::class, 'store']);
});

Route::post('/v1/embed/sessions', [EmbeddedSessionController::class, 'store'])
    ->middleware(['throttle:60,1', 'integration'])->name('api.embed.sessions.store');

Route::prefix('v1/mobile')->group(function () {
    Route::post('/login', [MobileAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware(['auth:sanctum', 'mobile.pilot', 'throttle:120,1'])->group(function () {
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/logout', [MobileAuthController::class, 'logout']);
        Route::get('/conversations', [MobileConversationController::class, 'index']);
        Route::get('/conversations/{conversation}/messages', [MobileConversationController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [ConversationMessageController::class, 'store']);
    });
});
