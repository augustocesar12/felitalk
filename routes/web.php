<?php

use App\Http\Controllers\AbacatePayWebhookController;
use App\Http\Controllers\AdminServerMetricsController;
use App\Http\Controllers\AsaasWebhookController;
use App\Http\Controllers\AssistantController;
use App\Http\Controllers\AssistantSetupController;
use App\Http\Controllers\AttendantSettingsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContactSettingsController;
use App\Http\Controllers\ConversationAIController;
use App\Http\Controllers\ConversationAttachmentController;
use App\Http\Controllers\ConversationAutomationController;
use App\Http\Controllers\ConversationCompanyController;
use App\Http\Controllers\ConversationContactController;
use App\Http\Controllers\ConversationContextSearchController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\ConversationFollowController;
use App\Http\Controllers\ConversationMessageController;
use App\Http\Controllers\ConversationSchedulingController;
use App\Http\Controllers\ConversationSyncController;
use App\Http\Controllers\CrmOpportunityController;
use App\Http\Controllers\CustomerAreaController;
use App\Http\Controllers\CustomerCompanyCnpjLookupController;
use App\Http\Controllers\CustomerCompanyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentSettingsController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\ErproLicenseWebhookController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventManualSaleController;
use App\Http\Controllers\EvolutionGoWebhookController;
use App\Http\Controllers\FeliMeetWebhookController;
use App\Http\Controllers\GuidedBeneficiaryController;
use App\Http\Controllers\GuidedGroupBookingController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\InternalRequestController;
use App\Http\Controllers\MeetingController;
use App\Http\Controllers\MessageTemplateController;
use App\Http\Controllers\MetaWhatsAppOnboardingController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\OpportunityController;
use App\Http\Controllers\OrganizationSettingsController;
use App\Http\Controllers\PagBankConnectController;
use App\Http\Controllers\PagBankWebhookController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\PlatformBillingController;
use App\Http\Controllers\PlatformBillingWebhookController;
use App\Http\Controllers\PrivacyRequestController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RealtimeTelemetryController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StaffMemberSettingsController;
use App\Http\Controllers\StudentSettingsController;
use App\Http\Controllers\TemporaryAttachmentLinkController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TutorialProgressController;
use App\Http\Controllers\WhatsAppCloudApiWebhookController;
use App\Http\Controllers\WhatsappInstanceController;
use App\Http\Controllers\WhatsAppOnboardingController;
use App\Services\Onboarding\OnboardingManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

require __DIR__.'/embed.php';
require __DIR__.'/platform.php';
require __DIR__.'/digital-sales.php';

Route::get('/', function () {
    if (auth()->guest()) {
        return redirect()->route('login');
    }
    if (auth()->user()->isSuperAdmin()) {
        return redirect()->route('platform.dashboard');
    }
    $organization = auth()->user()->organization;
    if ($organization && $organization->usesLegacyLocalLicensing() === false
        && app(OnboardingManager::class)->state($organization)->status !== 'completed') {
        return redirect()->route('onboarding.show');
    }

    return redirect()->route('conversations.index');
});

Route::get('/login', [AuthController::class, 'showLogin'])->middleware('guest')->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware(['guest', 'throttle:30,1'])->name('login.store');
Route::get('/register', [RegistrationController::class, 'create'])->middleware('guest')->name('register');
Route::post('/register', [RegistrationController::class, 'store'])->middleware(['guest', 'throttle:5,1'])->name('register.store');
Route::get('/forgot-password', [PasswordResetController::class, 'showForgotForm'])->middleware('guest')->name('password.request');
Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware(['guest', 'throttle:30,1'])->name('password.email');
Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset.form');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:30,1')->name('password.update');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::get('/email/verify', fn () => view('auth.verify-email'))
    ->middleware('auth')
    ->name('verification.notice');
Route::get('/email/verify/{id}/{hash}', EmailVerificationController::class)->name('verification.verify');
Route::post('/email/verification-notification', function (Request $request) {
    if ($request->user()->hasVerifiedEmail()) {
        return redirect()->route('conversations.index');
    }

    try {
        $request->user()->sendEmailVerificationNotification();
    } catch (Throwable $exception) {
        report($exception);

        return back()->with('email_delivery_error', true);
    }

    return back()->with('status', 'verification-link-sent');
})->middleware(['auth', 'throttle:6,1'])->name('verification.send');

Route::post('/webhooks/evolution-go', [EvolutionGoWebhookController::class, 'handle'])
    ->middleware('canonical.technical')
    ->name('webhooks.evolution-go');
Route::post('/webhooks/felimeet', FeliMeetWebhookController::class)
    ->middleware('throttle:120,1')->name('webhooks.felimeet');
Route::post('/webhooks/erpro/licensing', ErproLicenseWebhookController::class)
    ->middleware(['throttle:120,1', 'canonical.technical'])->name('webhooks.erpro.licensing');
Route::post('/webhooks/evolution-go/{instance}/{secret}', [EvolutionGoWebhookController::class, 'handle'])
    ->middleware('canonical.technical')
    ->whereNumber('instance')
    ->where('secret', '[A-Za-z0-9]{32,128}')
    ->name('webhooks.evolution-go.instance');
Route::post('/webhooks/abacatepay', [AbacatePayWebhookController::class, 'handle'])
    ->name('webhooks.abacatepay');
Route::post('/webhooks/abacatepay/{webhookSecret}', [AbacatePayWebhookController::class, 'handle'])
    ->where('webhookSecret', '[A-Za-z0-9_-]{16,255}')
    ->name('webhooks.abacatepay.with-secret');
Route::post('/webhooks/pagbank', [PagBankWebhookController::class, 'handle'])
    ->name('webhooks.pagbank');
Route::post('/webhooks/asaas', [AsaasWebhookController::class, 'handle'])->name('webhooks.asaas');
Route::post('/webhooks/platform-billing/pagbank', [PlatformBillingWebhookController::class, 'handle'])->name('webhooks.platform-billing.pagbank');
Route::post('/webhooks/platform-billing/asaas', [PlatformBillingWebhookController::class, 'handleAsaas'])->name('webhooks.platform-billing.asaas');
Route::get('/pay/{invoice}', [PlatformBillingController::class, 'pay'])->middleware('signed')->name('billing.pay');
Route::get('/webhooks/whatsapp-cloud-api', [WhatsAppCloudApiWebhookController::class, 'verify'])
    ->middleware('canonical.technical')
    ->name('webhooks.whatsapp-cloud-api');
Route::post('/webhooks/whatsapp-cloud-api', [WhatsAppCloudApiWebhookController::class, 'handle'])->middleware('canonical.technical');

Route::get('/d', [TemporaryAttachmentLinkController::class, 'show'])->middleware(['canonical.technical', 'throttle:30,1'])->name('attachments.temporary.show');
Route::post('/d', [TemporaryAttachmentLinkController::class, 'download'])->middleware(['canonical.technical', 'throttle:10,1'])->name('attachments.temporary.download');

Route::middleware(['auth', 'verified'])->prefix('onboarding')->name('onboarding.')->group(function () {
    Route::get('/', [OnboardingController::class, 'show'])->name('show');
    Route::post('/start', [OnboardingController::class, 'start'])->middleware('throttle:10,1')->name('start');
    Route::post('/steps/{step}', [OnboardingController::class, 'completeStep'])
        ->where('step', 'organization|channel|departments|team|operations')->name('steps.complete');
    Route::post('/steps/{step}/revisit', [OnboardingController::class, 'revisit'])
        ->where('step', 'organization|channel|departments|team|operations|review')->name('steps.revisit');
    Route::post('/complete', [OnboardingController::class, 'complete'])->middleware('throttle:10,1')->name('complete');
    Route::put('/organization', [OnboardingController::class, 'updateOrganization'])->name('organization.update');
    Route::post('/departments', [OnboardingController::class, 'storeDepartment'])->name('departments.store');
    Route::put('/departments/{department}', [OnboardingController::class, 'updateDepartment'])->name('departments.update');
    Route::delete('/departments/{department}', [OnboardingController::class, 'destroyDepartment'])->name('departments.destroy');
    Route::post('/team', [OnboardingController::class, 'inviteMember'])->name('team.store');
    Route::put('/operations', [OnboardingController::class, 'saveOperations'])->name('operations.update');
});

Route::middleware(['auth', 'verified', 'tenant'])->group(function () {
    Route::get('/assistant', [AssistantController::class, 'index'])->name('assistant.index');
    Route::post('/assistant/catalog/apply-prices', [AssistantController::class, 'applyCatalogPrices'])->middleware('throttle:10,1')->name('assistant.catalog.apply');
    Route::post('/assistant/catalog', [AssistantController::class, 'saveCatalog'])->middleware('throttle:30,1')->name('assistant.catalog');
    Route::get('/assistant/setup', [AssistantSetupController::class, 'show'])->name('assistant.setup');
    Route::post('/assistant/setup/select', [AssistantSetupController::class, 'select'])->middleware('throttle:10,1')->name('assistant.select');
    Route::post('/assistant/setup/dedicated', [AssistantSetupController::class, 'dedicated'])->middleware('throttle:4,1')->name('assistant.dedicated');
    Route::post('/assistant/setup/configure', [AssistantSetupController::class, 'configure'])->middleware('throttle:30,1')->name('assistant.configure');
    Route::post('/assistant/records/{record}/review', [AssistantController::class, 'review'])
        ->whereNumber('record')->name('assistant.review');
    Route::get('/assistant/history', [AssistantController::class, 'history'])->name('assistant.history');
    Route::post('/assistant/history/import', [AssistantController::class, 'importHistory'])->middleware('throttle:4,1')->name('assistant.history.import');
    Route::post('/assistant/history/analyze-batch', [AssistantController::class, 'analyzeHistoryBatch'])->middleware('throttle:4,1')->name('assistant.history.analyze-batch');
    Route::post('/assistant/history/{message}/analyze', [AssistantController::class, 'analyzeHistory'])->whereNumber('message')->middleware('throttle:30,1')->name('assistant.history.analyze');
    Route::get('/assistant/history/{message}/attachment', [AssistantController::class, 'historyAttachment'])->whereNumber('message')->name('assistant.history.attachment');
    Route::get('/assistant/export', [AssistantController::class, 'export'])->name('assistant.export');
    Route::prefix('customer-companies')->name('customer-companies.')->group(function () {
        Route::get('/', [CustomerCompanyController::class, 'index'])->name('index');
        Route::get('/create', [CustomerCompanyController::class, 'create'])->name('create');
        Route::post('/', [CustomerCompanyController::class, 'store'])->name('store');
        Route::get('/lookup-cnpj', CustomerCompanyCnpjLookupController::class)
            ->middleware('throttle:20,1')
            ->name('lookup-cnpj');
        Route::get('/{customerCompany}', [CustomerCompanyController::class, 'show'])->name('show');
        Route::get('/{customerCompany}/edit', [CustomerCompanyController::class, 'edit'])->name('edit');
        Route::put('/{customerCompany}', [CustomerCompanyController::class, 'update'])->name('update');
        Route::patch('/{customerCompany}/status', [CustomerCompanyController::class, 'toggleStatus'])->name('toggle-status');
        Route::post('/{customerCompany}/contacts', [CustomerCompanyController::class, 'linkContact'])->name('contacts.store');
        Route::patch('/{customerCompany}/contacts/{contact}', [CustomerCompanyController::class, 'updateContact'])->name('contacts.update');
        Route::delete('/{customerCompany}/contacts/{contact}', [CustomerCompanyController::class, 'unlinkContact'])->name('contacts.destroy');
        Route::patch('/{customerCompany}/contacts/{contact}/primary', [CustomerCompanyController::class, 'setPrimaryContact'])->name('contacts.primary');
    });
    Route::post('/onboarding/whatsapp/connect', [WhatsAppOnboardingController::class, 'connect'])
        ->middleware('throttle:10,1')
        ->name('onboarding.whatsapp.connect');
    Route::get('/onboarding/whatsapp/status', [WhatsAppOnboardingController::class, 'status'])
        ->middleware('throttle:30,1')
        ->name('onboarding.whatsapp.status');
    Route::get('/settings/whatsapp/meta/configuration', [MetaWhatsAppOnboardingController::class, 'configuration'])
        ->middleware('throttle:10,1')
        ->name('settings.whatsapp.meta.configuration');
    Route::post('/settings/whatsapp/meta/diagnostics', [MetaWhatsAppOnboardingController::class, 'diagnostic'])
        ->middleware('throttle:30,1')
        ->name('settings.whatsapp.meta.diagnostics');
    Route::post('/settings/whatsapp/meta/connect', [MetaWhatsAppOnboardingController::class, 'connect'])
        ->middleware('throttle:5,1')
        ->name('settings.whatsapp.meta.connect');
    Route::get('/dashboard', DashboardController::class)->middleware('feature:attendance')->name('dashboard');
    Route::get('/customer-area', CustomerAreaController::class)->name('customer-area.index');
    Route::middleware('feature:crm')->prefix('crm')->name('crm.')->group(function () {
        Route::get('/', [CrmOpportunityController::class, 'index'])->name('index');
        Route::post('/opportunities', [CrmOpportunityController::class, 'store'])->name('opportunities.store');
        Route::patch('/opportunities/{opportunity}/stage', [CrmOpportunityController::class, 'updateStage'])->name('opportunities.stage');
    });
    Route::middleware('feature:opportunities')->prefix('opportunities')->name('opportunities.')->group(function () {
        Route::get('/', [OpportunityController::class, 'index'])->name('index');
        Route::get('/{opportunity}', [OpportunityController::class, 'show'])->whereNumber('opportunity')->name('show');
        Route::post('/conversations/{conversation}', [OpportunityController::class, 'storeFromConversation'])->name('from-conversation');
        Route::patch('/{opportunity}/stage', [OpportunityController::class, 'moveStage'])->name('stage');
        Route::put('/{opportunity}', [OpportunityController::class, 'update'])->name('update');
        Route::delete('/{opportunity}', [OpportunityController::class, 'destroy'])->name('destroy');
        Route::get('/settings/pipelines', [PipelineController::class, 'index'])->name('pipelines.index');
        Route::post('/settings/pipelines', [PipelineController::class, 'store'])->name('pipelines.store');
        Route::put('/settings/pipelines/{pipeline}', [PipelineController::class, 'update'])->name('pipelines.update');
        Route::delete('/settings/pipelines/{pipeline}', [PipelineController::class, 'destroy'])->name('pipelines.destroy');
        Route::post('/settings/pipelines/{pipeline}/stages', [PipelineController::class, 'storeStage'])->name('pipelines.stages.store');
        Route::put('/settings/pipelines/{pipeline}/stages/{stage}', [PipelineController::class, 'updateStage'])->name('pipelines.stages.update');
        Route::delete('/settings/pipelines/{pipeline}/stages/{stage}', [PipelineController::class, 'destroyStage'])->name('pipelines.stages.destroy');
    });
    Route::get('/settings/pagbank-connect/callback', [PagBankConnectController::class, 'callback'])
        ->name('settings.pagbank-connect.callback');
    Route::prefix('events')->name('events.')->group(function () {
        Route::get('/sales', [EventManualSaleController::class, 'index'])->name('sales.index');
        Route::get('/sales/{event}', [EventManualSaleController::class, 'show'])->name('sales.show');
        Route::post('/sales/{event}/tables/{table}', [EventManualSaleController::class, 'store'])
            ->middleware('throttle:10,1')->name('sales.store');
        Route::get('/', [EventController::class, 'index'])->name('index');
        Route::get('/create', [EventController::class, 'create'])->name('create');
        Route::post('/', [EventController::class, 'store'])->name('store');
        Route::get('/{event}', [EventController::class, 'show'])->name('show');
        Route::get('/{event}/edit', [EventController::class, 'edit'])->name('edit');
        Route::put('/{event}', [EventController::class, 'update'])->name('update');
        Route::post('/{event}/sectors', [EventController::class, 'storeSector'])->name('sectors.store');
        Route::post('/{event}/sectors/{sector}/tables', [EventController::class, 'generateTables'])->name('tables.generate');
        Route::put('/{event}/tables/{table}', [EventController::class, 'updateTable'])->name('tables.update');
        Route::post('/{event}/carts/{cart}/cancel', [EventController::class, 'cancelCart'])->name('carts.cancel');
    });
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::view('/settings/notifications', 'settings.notifications.edit')->name('settings.notifications.edit');
    Route::get('/notifications/poll', [NotificationController::class, 'poll'])->name('notifications.poll');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    Route::get('/help/reports-roadmap', [HelpController::class, 'reportsRoadmap'])->name('help.reports-roadmap');
    Route::get('/help/producao-diagnostico', [HelpController::class, 'productionReadiness'])->name('help.production-readiness');
    Route::post('/tutorials/{tutorialKey}/progress', [TutorialProgressController::class, 'update'])->name('tutorials.progress.update');
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export/payments-xls', [ReportController::class, 'exportPaymentsXls'])->name('reports.export-payments-xls');
    Route::get('/reports/payments/{payment}/pagbank-homologation/{artifact}', [ReportController::class, 'downloadPagBankHomologationArtifact'])
        ->where('artifact', 'request|response|paid-webhook-request|paid-webhook-response')
        ->name('reports.payments.pagbank-homologation');
    Route::get('/admin/conversation-context-search', [ConversationContextSearchController::class, 'index'])->name('admin.conversation-context-search.index');
    Route::get('/admin/conversation-context-search/export/xls', [ConversationContextSearchController::class, 'exportXls'])->name('admin.conversation-context-search.export-xls');
    Route::post('/admin/conversation-context-search/ocr-batches', [ConversationContextSearchController::class, 'queueOcrBatch'])->name('admin.conversation-context-search.ocr-batches.store');
    Route::get('/admin/conversation-context-search/ocr-batches/{batchKey}', [ConversationContextSearchController::class, 'ocrBatchStatus'])->name('admin.conversation-context-search.ocr-batches.show');
    Route::post('/admin/conversation-context-search/sale-analysis-batches', [ConversationContextSearchController::class, 'queueSaleAnalysisBatch'])->name('admin.conversation-context-search.sale-analysis-batches.store');
    Route::get('/admin/conversation-context-search/sale-analysis-batches/{batchKey}', [ConversationContextSearchController::class, 'saleAnalysisBatchStatus'])->name('admin.conversation-context-search.sale-analysis-batches.show');
    Route::get('/admin/server-metrics', [AdminServerMetricsController::class, 'index'])->name('admin.server-metrics.index');
    Route::get('/admin/server-metrics/snapshot', [AdminServerMetricsController::class, 'snapshotJson'])->name('admin.server-metrics.snapshot');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/settings/organization', [OrganizationSettingsController::class, 'edit'])->name('settings.organization.edit');
    Route::put('/settings/organization', [OrganizationSettingsController::class, 'update'])->name('settings.organization.update');
    Route::prefix('settings/departments')->name('settings.departments.')->group(function () {
        Route::get('/', [DepartmentSettingsController::class, 'index'])->name('index');
        Route::get('/create', [DepartmentSettingsController::class, 'create'])->name('create');
        Route::post('/', [DepartmentSettingsController::class, 'store'])->name('store');
        Route::get('/{department}/edit', [DepartmentSettingsController::class, 'edit'])->name('edit');
        Route::put('/{department}', [DepartmentSettingsController::class, 'update'])->name('update');
        Route::post('/{department}/test-payment-provider', [DepartmentSettingsController::class, 'testPaymentProvider'])->name('test-payment-provider');
        Route::post('/{department}/configure-payment-webhook', [DepartmentSettingsController::class, 'configurePaymentWebhook'])->middleware('throttle:10,1')->name('configure-payment-webhook');
        Route::post('/{department}/test-payment-card', [DepartmentSettingsController::class, 'testPaymentCard'])->name('test-payment-card');
        Route::get('/{department}/pagbank-connect', [PagBankConnectController::class, 'redirect'])->name('pagbank-connect.redirect');
        Route::post('/{department}/pagbank-connect/application', [PagBankConnectController::class, 'storeApplication'])->name('pagbank-connect.application.store');
        Route::get('/{department}/pagbank-connect/homologation/{artifact}', [PagBankConnectController::class, 'downloadHomologationArtifact'])
            ->where('artifact', 'application-request|application-response|authorization-redirect|token-request|token-response|refresh-request|refresh-response')
            ->name('pagbank-connect.homologation');
        Route::delete('/{department}/pagbank-connect', [PagBankConnectController::class, 'disconnect'])->name('pagbank-connect.disconnect');
    });
    Route::prefix('settings/students')->name('settings.students.')->group(function () {
        Route::get('/', [StudentSettingsController::class, 'index'])->name('index');
        Route::get('/create', [StudentSettingsController::class, 'create'])->name('create');
        Route::post('/', [StudentSettingsController::class, 'store'])->name('store');
        Route::get('/{student}/edit', [StudentSettingsController::class, 'edit'])->name('edit');
        Route::put('/{student}', [StudentSettingsController::class, 'update'])->name('update');
    });
    Route::prefix('settings/staff-members')->name('settings.staff-members.')->group(function () {
        Route::get('/', [StaffMemberSettingsController::class, 'index'])->name('index');
        Route::get('/create', [StaffMemberSettingsController::class, 'create'])->name('create');
        Route::post('/', [StaffMemberSettingsController::class, 'store'])->name('store');
        Route::get('/{staffMember}/edit', [StaffMemberSettingsController::class, 'edit'])->name('edit');
        Route::put('/{staffMember}', [StaffMemberSettingsController::class, 'update'])->name('update');
    });
    Route::prefix('settings/contacts')->name('settings.contacts.')->group(function () {
        Route::get('/', [ContactSettingsController::class, 'index'])->name('index');
        Route::get('/create', [ContactSettingsController::class, 'create'])->name('create');
        Route::post('/', [ContactSettingsController::class, 'store'])->name('store');
        Route::get('/{contact}/edit', [ContactSettingsController::class, 'edit'])->name('edit');
        Route::put('/{contact}', [ContactSettingsController::class, 'update'])->name('update');
        Route::patch('/{contact}/toggle-active', [ContactSettingsController::class, 'toggleActive'])->name('toggle-active');
        Route::patch('/{contact}/anonymize', [ContactSettingsController::class, 'anonymize'])->name('anonymize');
        Route::delete('/{contact}', [ContactSettingsController::class, 'destroy'])->name('destroy');
    });
    Route::prefix('settings/privacy-requests')->name('settings.privacy-requests.')->group(function () {
        Route::get('/', [PrivacyRequestController::class, 'index'])->name('index');
        Route::post('/', [PrivacyRequestController::class, 'store'])->name('store');
        Route::patch('/{privacyRequest}', [PrivacyRequestController::class, 'update'])->name('update');
    });
    Route::prefix('settings/attendants')->name('settings.attendants.')->group(function () {
        Route::get('/', [AttendantSettingsController::class, 'index'])->name('index');
        Route::get('/create', [AttendantSettingsController::class, 'create'])->name('create');
        Route::post('/', [AttendantSettingsController::class, 'store'])->name('store');
        Route::get('/{user}/edit', [AttendantSettingsController::class, 'edit'])->name('edit');
        Route::put('/{user}', [AttendantSettingsController::class, 'update'])->name('update');
        Route::post('/{user}/resend-welcome', [AttendantSettingsController::class, 'resendWelcome'])->name('resend-welcome');
    });
    Route::prefix('settings/message-templates')->name('settings.message-templates.')->group(function () {
        Route::get('/', [MessageTemplateController::class, 'index'])->name('index');
        Route::get('/create', [MessageTemplateController::class, 'create'])->name('create');
        Route::post('/', [MessageTemplateController::class, 'store'])->name('store');
        Route::get('/{template}/edit', [MessageTemplateController::class, 'edit'])->name('edit');
        Route::put('/{template}', [MessageTemplateController::class, 'update'])->name('update');
    });

    Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
    Route::get('/conversations/refresh', [ConversationController::class, 'refresh'])->name('conversations.refresh');
    Route::get('/conversations/sync', ConversationSyncController::class)->name('conversations.sync');
    Route::post('/realtime/telemetry', RealtimeTelemetryController::class)
        ->middleware('throttle:120,1')
        ->name('realtime.telemetry');
    Route::post('/conversations/start', [ConversationController::class, 'start'])->name('conversations.start');
    Route::get('/internal-requests/create', [InternalRequestController::class, 'create'])->name('internal-requests.create');
    Route::post('/internal-requests', [InternalRequestController::class, 'store'])->name('internal-requests.store');
    Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
    Route::get('/tickets/inventory', [TicketController::class, 'inventory'])->name('inventory.index');
    Route::post('/tickets/inventory', [TicketController::class, 'storeInventory'])->name('inventory.store');
    Route::put('/tickets/inventory/{item}', [TicketController::class, 'updateInventory'])->name('inventory.update');
    Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->name('tickets.show');
    Route::post('/tickets/{ticket}/status', [TicketController::class, 'updateStatus'])->name('tickets.status');
    Route::post('/tickets/{ticket}/inventory-consumption', [TicketController::class, 'consumeInventory'])->name('tickets.inventory-consumption');
    Route::get('/conversations/attachments', [ConversationAttachmentController::class, 'index'])->name('conversations.attachments.index');
    Route::get('/conversations/attachments/data', [ConversationAttachmentController::class, 'data'])->name('conversations.attachments.data');
    Route::get('/conversations/deleted', [ConversationController::class, 'deleted'])->name('conversations.deleted');
    Route::post('/conversations/deleted/{conversation}/restore', [ConversationController::class, 'restore'])->name('conversations.restore');
    Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
    Route::post('/conversations/{conversation}/ai/{feature}', ConversationAIController::class)
        ->where('feature', 'summary|intent|topic|reply|opportunity')->middleware(['feature:ai', 'throttle:20,1'])->name('conversations.ai');
    Route::get('/conversations/{conversation}/messages/history', [ConversationMessageController::class, 'history'])->name('conversations.messages.history');
    Route::get('/conversations/{conversation}/messages/latest', [ConversationMessageController::class, 'latest'])->name('conversations.messages.latest');
    Route::get('/conversations/{conversation}/attachments/{attachment}', [ConversationAttachmentController::class, 'show'])->name('conversations.attachments.show');
    Route::get('/conversations/{conversation}/attachments', [ConversationAttachmentController::class, 'gallery'])->name('conversations.attachments.gallery');
    Route::post('/conversations/{conversation}/attachments/{attachment}/transcription', [ConversationAttachmentController::class, 'queueTranscription'])->name('conversations.attachments.transcription.store');
    Route::post('/conversations/{conversation}/assign', [ConversationController::class, 'assign'])->name('conversations.assign');
    Route::post('/conversations/{conversation}/follow', [ConversationFollowController::class, 'store'])->name('conversations.follow.store');
    Route::delete('/conversations/{conversation}/follow', [ConversationFollowController::class, 'destroy'])->name('conversations.follow.destroy');
    Route::post('/conversations/{conversation}/transfer-department', [ConversationController::class, 'transferDepartment'])->name('conversations.transfer-department');
    Route::post('/conversations/{conversation}/transfer-user', [ConversationController::class, 'transferUser'])->name('conversations.transfer-user');
    Route::patch('/conversations/{conversation}/customer-company', [ConversationCompanyController::class, 'update'])->name('conversations.customer-company.update');
    Route::post('/conversations/{conversation}/customer-company/link', [ConversationCompanyController::class, 'link'])->name('conversations.customer-company.link');
    Route::post('/conversations/{conversation}/close', [ConversationController::class, 'close'])->name('conversations.close');
    Route::post('/conversations/{conversation}/reopen', [ConversationController::class, 'reopen'])->name('conversations.reopen');
    Route::post('/conversations/{conversation}/automation/resume', [ConversationAutomationController::class, 'resumeWeb'])->name('conversations.automation.resume');
    Route::post('/conversations/{conversation}/automation/reopen', [ConversationAutomationController::class, 'reopenWeb'])->name('conversations.automation.reopen');
    Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy'])->name('conversations.destroy');
    Route::post('/conversations/{conversation}/messages', [ConversationMessageController::class, 'store'])->name('conversations.messages.store');
    Route::prefix('/conversations/{conversation}/scheduling')->name('conversations.scheduling.')->group(function () {
        Route::get('/state', [ConversationSchedulingController::class, 'state'])->name('state');
        Route::get('/group-beneficiaries', [GuidedBeneficiaryController::class, 'index'])->name('group-beneficiaries.index');
        Route::get('/group-booking', [GuidedGroupBookingController::class, 'state'])->name('group-booking.state');
        Route::post('/group-booking/plan', [GuidedGroupBookingController::class, 'plan'])->name('group-booking.plan');
        Route::post('/group-booking/confirm', [GuidedGroupBookingController::class, 'confirm'])->name('group-booking.confirm');
        Route::post('/group-booking/release', [GuidedGroupBookingController::class, 'release'])->name('group-booking.release');
        Route::post('/group-booking/reconcile', [GuidedGroupBookingController::class, 'reconcile'])->name('group-booking.reconcile');
        Route::post('/group-beneficiaries/{beneficiary}', [GuidedBeneficiaryController::class, 'store'])->where('beneficiary', '[0-9]+-[0-9]+')->name('group-beneficiaries.store');
        Route::get('/services', [ConversationSchedulingController::class, 'services'])->name('services');
        Route::get('/professionals', [ConversationSchedulingController::class, 'professionals'])->name('professionals');
        Route::get('/availability', [ConversationSchedulingController::class, 'availability'])->name('availability');
        Route::get('/customers/search', [ConversationSchedulingController::class, 'searchCustomers'])->name('customers.search');
        Route::post('/customers', [ConversationSchedulingController::class, 'createCustomer'])->name('customers.store');
        Route::post('/customer-link', [ConversationSchedulingController::class, 'linkCustomer'])->name('customer-link.store');
        Route::post('/appointments', [ConversationSchedulingController::class, 'createAppointment'])->name('appointments.store');
        Route::patch('/appointments/{appointment}', [ConversationSchedulingController::class, 'updateAppointment'])->name('appointments.update');
        Route::post('/sso', [ConversationSchedulingController::class, 'sso'])->name('sso.store');
    });
    Route::post('/conversations/{conversation}/meetings', [MeetingController::class, 'store'])->middleware('throttle:5,1')->name('conversations.meetings.store');
    Route::post('/conversations/{conversation}/meetings/{meeting}/invite', [MeetingController::class, 'invite'])->middleware('throttle:10,1')->name('conversations.meetings.invite');
    Route::post('/conversations/{conversation}/meetings/{meeting}/end', [MeetingController::class, 'end'])->middleware('throttle:10,1')->name('conversations.meetings.end');
    Route::post('/conversations/{conversation}/meetings/{meeting}/refresh', [MeetingController::class, 'refresh'])->middleware('throttle:10,1')->name('conversations.meetings.refresh');
    Route::put('/conversations/{conversation}/messages/{message}', [ConversationMessageController::class, 'update'])->name('conversations.messages.update');
    Route::delete('/conversations/{conversation}/messages/{message}', [ConversationMessageController::class, 'destroy'])->name('conversations.messages.destroy');
    Route::post('/conversations/{conversation}/attachments', [ConversationMessageController::class, 'storeAttachment'])->name('conversations.attachments.store');
    Route::post('/conversations/{conversation}/messages/{message}/retry', [ConversationMessageController::class, 'retry'])->name('conversations.messages.retry');
    Route::post('/conversations/{conversation}/messages/{message}/shared-contact', [ConversationContactController::class, 'createFromSharedMessage'])->name('conversations.messages.shared-contact.store');
    Route::put('/conversations/{conversation}/contact', [ConversationContactController::class, 'update'])->name('conversations.contact.update');

    Route::prefix('settings/whatsapp-instances')->name('settings.whatsapp-instances.')->group(function () {
        Route::get('/', [WhatsappInstanceController::class, 'index'])->name('index');
        Route::get('/create', [WhatsappInstanceController::class, 'create'])->name('create');
        Route::post('/', [WhatsappInstanceController::class, 'store'])->name('store');
        Route::get('/{instance}/edit', [WhatsappInstanceController::class, 'edit'])->name('edit');
        Route::put('/{instance}', [WhatsappInstanceController::class, 'update'])->name('update');
        Route::delete('/{instance}', [WhatsappInstanceController::class, 'destroy'])->name('destroy');
        Route::post('/{instance}/test', [WhatsappInstanceController::class, 'test'])->name('test');
        Route::post('/{instance}/test-email', [WhatsappInstanceController::class, 'testEmail'])->name('test-email');
        Route::post('/{instance}/test-portal-notification', [WhatsappInstanceController::class, 'testPortalNotification'])->name('test-portal-notification');
        Route::post('/{instance}/test-transfer-notification', [WhatsappInstanceController::class, 'testTransferNotification'])->name('test-transfer-notification');
        Route::post('/{instance}/test-ai-summary', [WhatsappInstanceController::class, 'testAiSummary'])->name('test-ai-summary');
        Route::post('/{instance}/disconnect-meta', [MetaWhatsAppOnboardingController::class, 'disconnect'])
            ->middleware('throttle:5,1')->name('disconnect-meta');
    });
});

require __DIR__.'/digital-portal.php';
