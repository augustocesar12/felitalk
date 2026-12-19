<?php

use App\Http\Controllers\DigitalAsaasWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/digital-sales/asaas', DigitalAsaasWebhookController::class)
    ->middleware(['throttle:120,1', 'canonical.technical'])->name('webhooks.digital-sales.asaas');

Route::prefix('v1/integrations/digital-sales')->middleware(['throttle:60,1', 'integration'])->group(function () {
    Route::get('/knowledge', [\App\Http\Controllers\DigitalIntegrationController::class, 'knowledge']);
    Route::get('/catalog', [\App\Http\Controllers\DigitalIntegrationController::class, 'catalog']);
    Route::post('/orders', [\App\Http\Controllers\DigitalIntegrationController::class, 'order']);
    Route::post('/orders/{order}/charge', [\App\Http\Controllers\DigitalIntegrationController::class, 'charge'])->whereUuid('order');
});
