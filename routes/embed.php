<?php

use App\Http\Controllers\ConversationAttachmentController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\EmbeddedSessionController;
use Illuminate\Support\Facades\Route;

Route::get('/embed/access/{token}', [EmbeddedSessionController::class, 'exchange'])
    ->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:60,1')->name('embed.access');

Route::prefix('embed/{embedSession}/conversations/{conversation}')->name('embed.conversations.')
    ->middleware('embedded')->group(function () {
        Route::get('/', [ConversationController::class, 'show'])->name('show');
        Route::get('/messages/latest', [ConversationMessageController::class, 'latest'])->name('messages.latest');
        Route::post('/messages', [ConversationMessageController::class, 'store'])->name('messages.store');
        Route::put('/messages/{message}', [ConversationMessageController::class, 'update'])->name('messages.update');
        Route::delete('/messages/{message}', [ConversationMessageController::class, 'destroy'])->name('messages.destroy');
        Route::post('/messages/{message}/retry', [ConversationMessageController::class, 'retry'])->name('messages.retry');
        Route::post('/attachments', [ConversationMessageController::class, 'storeAttachment'])->name('attachments.store');
        Route::get('/attachments/{attachment}', [ConversationAttachmentController::class, 'show'])->name('attachments.show');
        Route::post('/assign', [ConversationController::class, 'assign'])->name('assign');
        Route::post('/close', [ConversationController::class, 'close'])->name('close');
        Route::post('/reopen', [ConversationController::class, 'reopen'])->name('reopen');
        Route::post('/transfer-department', [ConversationController::class, 'transferDepartment'])->name('transfer-department');
        Route::post('/transfer-user', [ConversationController::class, 'transferUser'])->name('transfer-user');
    });
