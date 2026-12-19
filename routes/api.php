<?php

use App\Http\Controllers\Api\Mobile\MobileAuthController;
use App\Http\Controllers\Api\Mobile\MobileConversationController;
use App\Http\Controllers\Api\Mobile\MobileOperationsController;
use App\Http\Controllers\Api\Mobile\MobilePushDeviceController;
use App\Http\Controllers\Api\Mobile\MobileSchedulingController;
use App\Http\Controllers\Api\PlatformProvisioningController;
use App\Http\Controllers\AssistantWebhookController;
use App\Http\Controllers\ConversationAttachmentController;
use App\Http\Controllers\ConversationAutomationController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ConversationSchedulingController;
use App\Http\Controllers\EmbeddedSessionController;
use App\Http\Controllers\GuidedSchedulingController;
use App\Http\Controllers\GuidedSchedulingInterpretationController;
use App\Http\Controllers\IntegrationCommandController;
use App\Http\Controllers\MetaWhatsAppOnboardingController;
use App\Http\Controllers\SharedGuidedGatewayController;
use App\Http\Controllers\WhatsAppOnboardingController;
use App\Http\Middleware\AuthenticateSharedGuidedTurn;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/assistant/{channel}', AssistantWebhookController::class)
    ->whereUuid('channel')->middleware(['throttle:240,1', 'canonical.technical'])->name('webhooks.assistant');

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
    Route::post('/guided-scheduling/events', [GuidedSchedulingController::class, 'store']);
    Route::get('/guided-scheduling/conversations/{conversation}/context', [GuidedSchedulingInterpretationController::class, 'context'])
        ->whereNumber('conversation');
    Route::post('/guided-scheduling/interpretations', [GuidedSchedulingInterpretationController::class, 'store']);
});

// Shared n8n access is limited to an authenticated event's guided turn.
Route::prefix('v1/automation/shared-guided')->middleware('throttle:120,1')->group(function () {
    Route::post('/resolve', [SharedGuidedGatewayController::class, 'resolve']);
    Route::middleware(AuthenticateSharedGuidedTurn::class)->group(function () {
        Route::get('/conversations/{conversation}/context', [GuidedSchedulingInterpretationController::class, 'context'])->whereNumber('conversation');
        Route::post('/interpretations', [GuidedSchedulingInterpretationController::class, 'store']);
        Route::post('/events', [GuidedSchedulingController::class, 'store'])->name('shared-guided.events');
    });
});

Route::post('/v1/embed/sessions', [EmbeddedSessionController::class, 'store'])
    ->middleware(['throttle:60,1', 'integration'])->name('api.embed.sessions.store');

Route::prefix('v1/mobile')->group(function () {
    Route::post('/login', [MobileAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/erpro-exchange', [MobileAuthController::class, 'erproExchange'])->middleware('throttle:10,1');
    Route::middleware(['auth:sanctum', 'mobile.pilot', 'throttle:120,1'])->group(function () {
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/push-devices', [MobilePushDeviceController::class, 'store'])->middleware('throttle:20,1');
        Route::delete('/push-devices/{installation}', [MobilePushDeviceController::class, 'destroy'])->whereUuid('installation');
        Route::post('/logout', [MobileAuthController::class, 'logout']);
        Route::get('/home', [MobileOperationsController::class, 'home']);
        Route::get('/onboarding', [MobileOperationsController::class, 'onboarding']);
        Route::post('/onboarding/start', [MobileOperationsController::class, 'startOnboarding'])->middleware('throttle:10,1');
        Route::post('/onboarding/steps/{step}', [MobileOperationsController::class, 'completeOnboardingStep'])
            ->where('step', 'organization|channel|departments|team|operations');
        Route::post('/onboarding/steps/{step}/revisit', [MobileOperationsController::class, 'revisitOnboardingStep'])
            ->where('step', 'organization|channel|departments|team|operations|review');
        Route::get('/channels', [MobileOperationsController::class, 'channels']);
        Route::post('/channels/{instance}/disconnect', [MobileOperationsController::class, 'disconnectChannel'])
            ->whereNumber('instance')->middleware('throttle:5,1');
        Route::post('/channels/evolution/connect', [WhatsAppOnboardingController::class, 'connect'])->middleware('throttle:10,1');
        Route::get('/channels/evolution/status', [WhatsAppOnboardingController::class, 'status'])->middleware('throttle:30,1');
        Route::get('/channels/meta/configuration', [MetaWhatsAppOnboardingController::class, 'configuration'])->middleware('throttle:10,1');
        Route::post('/channels/meta/connect', [MetaWhatsAppOnboardingController::class, 'connect'])->middleware('throttle:5,1');
        Route::post('/conversations/{conversation}/automation/resume', [ConversationAutomationController::class, 'resume']);
        Route::post('/conversations/{conversation}/reopen', [ConversationAutomationController::class, 'reopen']);
        Route::post('/conversations/{conversation}/claim', [ConversationAutomationController::class, 'claim']);
        Route::get('/conversations', [MobileConversationController::class, 'index']);
        Route::post('/conversations/{conversation}/close', [ConversationController::class, 'close']);
        Route::get('/scheduling/appointments', [MobileSchedulingController::class, 'appointments']);
        Route::get('/scheduling/services', [MobileSchedulingController::class, 'services']);
        Route::get('/scheduling/management/services', [MobileSchedulingController::class, 'managedServices']);
        Route::post('/scheduling/management/services', [MobileSchedulingController::class, 'createManagedService']);
        Route::patch('/scheduling/management/services/{service}', [MobileSchedulingController::class, 'updateManagedService'])->whereNumber('service');
        Route::get('/scheduling/management/financial-summary', [MobileSchedulingController::class, 'financialSummary']);
        Route::get('/scheduling/management/receipts', [MobileSchedulingController::class, 'receipts']);
        Route::get('/scheduling/management/professionals', [MobileSchedulingController::class, 'managedProfessionals']);
        Route::post('/scheduling/management/professionals', [MobileSchedulingController::class, 'createManagedProfessional']);
        Route::patch('/scheduling/management/professionals/{professional}', [MobileSchedulingController::class, 'updateManagedProfessional'])->whereNumber('professional');
        Route::put('/scheduling/management/professionals/{professional}/schedules/{weekday}', [MobileSchedulingController::class, 'putProfessionalSchedule'])->whereNumber(['professional', 'weekday']);
        Route::delete('/scheduling/management/professionals/{professional}/schedules/{weekday}', [MobileSchedulingController::class, 'deleteProfessionalSchedule'])->whereNumber(['professional', 'weekday']);
        Route::post('/scheduling/management/professionals/{professional}/blocks', [MobileSchedulingController::class, 'createProfessionalBlock'])->whereNumber('professional');
        Route::delete('/scheduling/management/professionals/{professional}/blocks/{block}', [MobileSchedulingController::class, 'deleteProfessionalBlock'])->whereNumber(['professional', 'block']);
        Route::get('/scheduling/management/reminder-settings', [MobileSchedulingController::class, 'reminderSettings']);
        Route::patch('/scheduling/management/reminder-settings', [MobileSchedulingController::class, 'updateReminderSettings']);
        Route::get('/scheduling/management/accounts', [MobileSchedulingController::class, 'financialAccounts']);
        Route::post('/scheduling/appointments/{appointment}/manual-payment', [MobileSchedulingController::class, 'recordManualPayment'])->whereNumber('appointment');
        Route::post('/scheduling/appointments/{appointment}/infinite-tap/attempts', [MobileSchedulingController::class, 'startInfiniteTapPoc'])->whereNumber('appointment');
        Route::post('/scheduling/appointments/{appointment}/infinite-checkout/attempts', [MobileSchedulingController::class, 'startInfiniteCheckoutPoc'])->whereNumber('appointment');
        Route::post('/scheduling/infinite-tap/attempts/{orderId}/return', [MobileSchedulingController::class, 'returnInfiniteTapPoc'])->whereUuid('orderId');
        Route::get('/scheduling/customers/search', [MobileSchedulingController::class, 'searchCustomers']);
        Route::post('/scheduling/customers', [MobileSchedulingController::class, 'createCustomer']);
        Route::post('/scheduling/appointments', [MobileSchedulingController::class, 'createAppointment']);
        Route::patch('/scheduling/appointments/{appointment}/customer', [MobileSchedulingController::class, 'linkCustomer'])->whereNumber('appointment');
        Route::get('/scheduling/professionals', [MobileSchedulingController::class, 'professionals']);
        Route::get('/scheduling/availability', [MobileSchedulingController::class, 'availability']);
        Route::patch('/scheduling/appointments/{appointment}', [MobileSchedulingController::class, 'reschedule'])->whereNumber('appointment');
        Route::patch('/scheduling/appointments/{appointment}/status', [MobileSchedulingController::class, 'updateStatus'])->whereNumber('appointment');
        Route::get('/conversations/{conversation}/messages', [MobileConversationController::class, 'messages']);
        Route::get('/conversations/{conversation}/attachments/{attachment}', [ConversationAttachmentController::class, 'show']);
        Route::post('/conversations/{conversation}/attachments/{attachment}/transcription', [MobileConversationController::class, 'transcribe']);
        Route::post('/conversations/{conversation}/messages', [ConversationMessageController::class, 'store']);
        Route::prefix('/conversations/{conversation}/scheduling')->group(function () {
            Route::get('/state', [ConversationSchedulingController::class, 'state']);
            Route::get('/services', [ConversationSchedulingController::class, 'services']);
            Route::get('/professionals', [ConversationSchedulingController::class, 'professionals']);
            Route::get('/availability', [ConversationSchedulingController::class, 'availability']);
            Route::get('/customers/search', [ConversationSchedulingController::class, 'searchCustomers']);
            Route::post('/customers', [ConversationSchedulingController::class, 'createCustomer']);
            Route::post('/customer-link', [ConversationSchedulingController::class, 'linkCustomer']);
            Route::post('/appointments', [ConversationSchedulingController::class, 'createAppointment']);
            Route::patch('/appointments/{appointment}', [ConversationSchedulingController::class, 'updateAppointment']);
        });
    });
});

require __DIR__.'/digital-api.php';
require __DIR__.'/digital-mobile.php';
