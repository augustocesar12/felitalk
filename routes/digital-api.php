<?php

use App\Http\Controllers\DigitalAsaasWebhookController;
use App\Http\Controllers\DigitalIntegrationController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/digital-sales/asaas', DigitalAsaasWebhookController::class)
    ->middleware(['throttle:120,1', 'canonical.technical'])->name('webhooks.digital-sales.asaas');

Route::prefix('v1/integrations/digital-sales')->middleware(['throttle:60,1', 'integration'])->group(function () {
    Route::get('/knowledge', [DigitalIntegrationController::class, 'knowledge']);
    Route::get('/state', [DigitalIntegrationController::class, 'state']);
    Route::get('/catalog', [DigitalIntegrationController::class, 'catalog']);
    Route::post('/orders', [DigitalIntegrationController::class, 'order']);
    Route::post('/orders/{order}/charge', [DigitalIntegrationController::class, 'charge'])->whereUuid('order');
});
