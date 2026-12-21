<?php

use App\Http\Controllers\DigitalPortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('digital-portal')->name('digital-portal.')->group(function () {
    Route::get('/acesso-direto', [DigitalPortalController::class, 'direct'])->name('direct');
    Route::post('/acesso-direto', [DigitalPortalController::class, 'directConsume'])
        ->middleware('throttle:20,1')->name('direct.consume');
    Route::get('/empresa/{organization}', [DigitalPortalController::class, 'login'])->whereNumber('organization')->name('login');
    Route::post('/empresa/{organization}', [DigitalPortalController::class, 'requestLink'])
        ->whereNumber('organization')->middleware('throttle:10,1')->name('request');
    Route::get('/acesso/{token}', [DigitalPortalController::class, 'confirm'])
        ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1')->name('confirm');
    Route::post('/acesso/{token}', [DigitalPortalController::class, 'consume'])
        ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:15,1')->name('consume');
    Route::get('/materiais', [DigitalPortalController::class, 'materials'])->name('materials');
    Route::post('/sair', [DigitalPortalController::class, 'logout'])->name('logout');
});
