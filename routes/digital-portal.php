<?php

use App\Http\Controllers\DigitalBuyerAuthController;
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
    Route::prefix('/empresa/{organization}')->where(['organization' => '[0-9]+'])->group(function () {
        Route::get('/senha', [DigitalBuyerAuthController::class, 'passwordForm'])->name('buyer.password');
        Route::post('/senha', [DigitalBuyerAuthController::class, 'login'])->middleware('throttle:20,1')->name('buyer.login');
        Route::get('/ativar', [DigitalBuyerAuthController::class, 'activateForm'])->name('buyer.activate');
        Route::post('/ativar', [DigitalBuyerAuthController::class, 'activate'])->middleware('throttle:10,1')->name('buyer.activate.submit');
        Route::get('/recuperar', [DigitalBuyerAuthController::class, 'forgot'])->name('buyer.forgot');
        Route::post('/recuperar', [DigitalBuyerAuthController::class, 'requestOtp'])->middleware('throttle:10,1')->name('buyer.otp');
        Route::get('/redefinir', [DigitalBuyerAuthController::class, 'resetForm'])->name('buyer.reset');
        Route::post('/redefinir', [DigitalBuyerAuthController::class, 'reset'])->middleware('throttle:10,1')->name('buyer.reset.submit');
    });
    Route::get('/materiais', [DigitalPortalController::class, 'materials'])->name('materials');
    Route::post('/sair', [DigitalPortalController::class, 'logout'])->name('logout');
});
