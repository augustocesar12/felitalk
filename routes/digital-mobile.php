<?php

use App\Http\Controllers\Api\Mobile\MobileDigitalChatSaleController;
use App\Http\Controllers\Api\Mobile\MobileDigitalSalesController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/mobile/digital-sales')->middleware(['auth:sanctum', 'mobile.pilot', 'throttle:60,1'])->group(function () {
    Route::get('/', [MobileDigitalSalesController::class, 'index']);
    Route::post('/orders', [MobileDigitalSalesController::class, 'order']);
    Route::post('/orders/{order}/charge', [MobileDigitalSalesController::class, 'charge'])->whereNumber('order');
    Route::post('/grants/{grant}/link', [MobileDigitalSalesController::class, 'link'])->whereNumber('grant');
    Route::post('/courtesies', [MobileDigitalSalesController::class, 'courtesy']);
    Route::post('/courtesies/{grant}/revoke', [MobileDigitalSalesController::class, 'revoke'])->whereNumber('grant');
});

Route::prefix('v1/mobile/digital-sales')->middleware(['auth:sanctum', 'mobile.pilot', 'throttle:60,1'])->group(function () {
    Route::get('/conversations/{conversation}', [MobileDigitalChatSaleController::class, 'index'])->whereNumber('conversation');
    Route::post('/conversations/{conversation}/orders/{order}/reissue', [MobileDigitalChatSaleController::class, 'reissue'])->whereNumber('conversation')->whereNumber('order');
    Route::post('/conversations/{conversation}/orders/{order}/recover', [MobileDigitalChatSaleController::class, 'recover'])->whereNumber('conversation')->whereNumber('order');
    Route::post('/conversations/{conversation}/sales', [MobileDigitalChatSaleController::class, 'sell'])->whereNumber('conversation');
    Route::post('/conversations/{conversation}/orders', [MobileDigitalChatSaleController::class, 'store'])->whereNumber('conversation');
    Route::post('/conversations/{conversation}/orders/{order}/confirm', [MobileDigitalChatSaleController::class, 'confirm'])->whereNumber('conversation')->whereNumber('order');
    Route::match(['get', 'post'], '/automation', [MobileDigitalChatSaleController::class, 'automation']);
});
