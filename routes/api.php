<?php

use App\Http\Controllers\EmbeddedSessionController;
use App\Http\Controllers\IntegrationCommandController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\PlatformProvisioningController;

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
