<?php

use App\Http\Controllers\DigitalSalesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'tenant'])->prefix('digital-sales')->name('digital-sales.')->group(function () {
    Route::get('/', [DigitalSalesController::class, 'index'])->name('index');
    Route::get('/assisted-sale', [DigitalSalesController::class, 'assistedSale'])->name('assisted-sale');
    Route::post('/assisted-sale', [DigitalSalesController::class, 'releaseAssistedSale'])->middleware('throttle:10,1')->name('assisted-sale.release');
    Route::post('/automation', [DigitalSalesController::class, 'automation'])->name('automation');
    Route::post('/knowledge', [DigitalSalesController::class, 'knowledge'])->name('knowledge.store');
    Route::post('/knowledge/{entry}/toggle', [DigitalSalesController::class, 'toggleKnowledge'])->whereNumber('entry')->name('knowledge.toggle');
    Route::post('/products', [DigitalSalesController::class, 'product'])->name('products.store');
    Route::put('/products/{product}', [DigitalSalesController::class, 'updateProduct'])->whereNumber('product')->name('products.update');
    Route::put('/knowledge/{entry}', [DigitalSalesController::class, 'updateKnowledge'])->whereNumber('entry')->name('knowledge.update');
    Route::post('/products/{product}/toggle', [DigitalSalesController::class, 'toggle'])->whereNumber('product')->name('products.toggle');
    Route::post('/orders', [DigitalSalesController::class, 'order'])->name('orders.store');
    Route::post('/orders/{order}/charge', [DigitalSalesController::class, 'charge'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.charge');
    Route::post('/orders/{order}/bind-email', [DigitalSalesController::class, 'bindEmail'])->whereNumber('order')->middleware('throttle:10,1')->name('orders.bind-email');
    Route::post('/orders/{order}/resend', [DigitalSalesController::class, 'resend'])->whereNumber('order')->middleware('throttle:5,1')->name('orders.resend');
    Route::post('/courtesies', [DigitalSalesController::class, 'courtesy'])->name('courtesies.store');
    Route::post('/grants/{grant}/revoke', [DigitalSalesController::class, 'revoke'])->whereNumber('grant')->name('grants.revoke');
    Route::post('/grants/{grant}/links/revoke', [DigitalSalesController::class, 'revokeBuyerLinks'])->whereNumber('grant')->name('grants.links.revoke');
    Route::post('/grants/{grant}/link', [DigitalSalesController::class, 'link'])->whereNumber('grant')->name('grants.link');
});
Route::get('/digital-download/{grant}', [DigitalSalesController::class, 'download'])
    ->whereUuid('grant')->middleware(['throttle:30,1'])->name('digital-sales.download');

Route::get('/digital-download/{grant}/files/{product}', [DigitalSalesController::class, 'bundleFile'])
    ->whereUuid('grant')->whereNumber('product')->middleware(['throttle:30,1'])->name('digital-sales.bundle-file');
