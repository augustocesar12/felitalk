<?php

use App\Http\Controllers\PlatformAutomationController;
use App\Http\Controllers\PlatformBillingController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\PlatformConversationCleanupController;
use App\Http\Controllers\PlatformDomainController;
use App\Http\Controllers\PlatformMetaController;
use App\Http\Controllers\PlatformOperationsController;
use Illuminate\Support\Facades\Route;

Route::prefix('platform')->name('platform.')->middleware(['auth', 'platform.admin'])->group(function () {
    Route::get('/', [PlatformController::class, 'dashboard'])->name('dashboard');
    Route::get('/organizations', [PlatformController::class, 'organizations'])->name('organizations');
    Route::get('/organizations/{organization}', [PlatformController::class, 'organization'])->name('organization');
    Route::get('/organizations/{organization}/conversations/cleanup', [PlatformConversationCleanupController::class, 'preview'])
        ->name('organizations.conversations.cleanup.preview');
    Route::post('/organizations/{organization}/conversations/cleanup', [PlatformConversationCleanupController::class, 'execute'])
        ->middleware('throttle:3,1')->name('organizations.conversations.cleanup.execute');
    Route::delete('/organizations/{organization}', [PlatformController::class, 'destroyOrganization'])
        ->middleware('throttle:3,1')->name('organizations.destroy');
    Route::post('/organizations/{organization}/view', [PlatformController::class, 'startView'])->middleware('throttle:10,1')->name('view.start');
    Route::post('/view/stop', [PlatformController::class, 'stopView'])->name('view.stop');
    Route::get('/audit', [PlatformController::class, 'audit'])->name('audit');
    Route::get('/operations', [PlatformOperationsController::class, 'index'])->name('operations');
    Route::get('/domains', [PlatformDomainController::class, 'index'])->name('domains');
    Route::post('/domains', [PlatformDomainController::class, 'store'])->name('domains.store');
    Route::post('/domains/{domain}/verify', [PlatformDomainController::class, 'verify'])->middleware('throttle:10,1')->name('domains.verify');
    Route::post('/domains/{domain}/activate', [PlatformDomainController::class, 'activate'])->middleware('throttle:10,1')->name('domains.activate');
    Route::delete('/domains/{domain}', [PlatformDomainController::class, 'destroy'])->name('domains.destroy');
    Route::get('/billing', [PlatformBillingController::class, 'index'])->name('billing');
    Route::get('/meta', [PlatformMetaController::class, 'edit'])->name('meta.edit');
    Route::put('/meta', [PlatformMetaController::class, 'update'])->name('meta.update');
    Route::post('/meta/test', [PlatformMetaController::class, 'test'])->middleware('throttle:5,1')->name('meta.test');
    Route::post('/meta/platform-phone/register', [PlatformMetaController::class, 'registerPhone'])
        ->middleware('throttle:5,1')->name('meta.platform-phone.register');
    Route::post('/meta/platform-phone/request-code', [PlatformMetaController::class, 'requestPhoneCode'])
        ->middleware('throttle:5,1')->name('meta.platform-phone.request-code');
    Route::put('/billing/settings', [PlatformBillingController::class, 'settings'])->name('billing.settings');
    Route::post('/billing/webhook', [PlatformBillingController::class, 'configureWebhook'])->middleware('throttle:5,1')->name('billing.webhook');
    Route::post('/billing/plans', [PlatformBillingController::class, 'storePlan'])->name('billing.plans.store');
    Route::put('/billing/plans/{plan}', [PlatformBillingController::class, 'updatePlan'])->name('billing.plans.update');
    Route::post('/billing/subscriptions', [PlatformBillingController::class, 'subscribe'])->name('billing.subscriptions.store');
    Route::put('/billing/subscriptions/{subscription}', [PlatformBillingController::class, 'updateSubscription'])->name('billing.subscriptions.update');
    Route::post('/billing/subscriptions/{subscription}/invoice', [PlatformBillingController::class, 'issue'])->name('billing.invoices.issue');
    Route::get('/automations', [PlatformAutomationController::class, 'index'])->name('automations');
    Route::post('/automations/templates/service-scheduling/export', [PlatformAutomationController::class, 'exportSchedulingTemplate'])->middleware('throttle:10,1')->name('automations.templates.service-scheduling.export');
    Route::post('/automations/shared-guided', [PlatformAutomationController::class, 'updateSharedGuided'])->name('automations.shared-guided');
    Route::get('/automations/guide', [PlatformAutomationController::class, 'guide'])->name('automations.guide');
    Route::get('/automations/deliveries', [PlatformAutomationController::class, 'deliveries'])->name('automations.deliveries');
    Route::post('/automations/deliveries/{delivery}/retry', [PlatformAutomationController::class, 'retryDelivery'])->name('automations.deliveries.retry');
    Route::post('/automations/deliveries/{delivery}/cancel', [PlatformAutomationController::class, 'cancelDelivery'])->name('automations.deliveries.cancel');
    Route::post('/automations/alerts/{alert}/resolve', [PlatformAutomationController::class, 'resolveAlert'])->name('automations.alerts.resolve');
    Route::put('/automations/hosts', [PlatformAutomationController::class, 'updateHosts'])->name('automations.hosts');
    Route::put('/organizations/{organization}/automation-engine', [PlatformAutomationController::class, 'updateEngine'])->name('organizations.automation-engine');
    Route::put('/organizations/{organization}/automation-configuration', [PlatformAutomationController::class, 'updateConfiguration'])->name('organizations.automation-configuration');
    Route::post('/organizations/{organization}/automation-webhooks', [PlatformAutomationController::class, 'storeWebhook'])->name('organizations.automation-webhooks.store');
    Route::put('/organizations/{organization}/automation-webhooks/{webhook}', [PlatformAutomationController::class, 'updateWebhook'])->name('organizations.automation-webhooks.update');
    Route::post('/organizations/{organization}/automation-webhooks/{webhook}/test', [PlatformAutomationController::class, 'testWebhook'])->middleware('throttle:10,1')->name('organizations.automation-webhooks.test');
    Route::delete('/organizations/{organization}/automation-webhooks/{webhook}', [PlatformAutomationController::class, 'destroyWebhook'])->name('organizations.automation-webhooks.destroy');
    Route::post('/organizations/{organization}/integration-applications', [PlatformAutomationController::class, 'storeApplication'])->name('organizations.integration-applications.store');
    Route::put('/organizations/{organization}/integration-applications/{application}', [PlatformAutomationController::class, 'updateApplication'])->name('organizations.integration-applications.update');
});
