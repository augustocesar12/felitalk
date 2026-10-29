<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\AI\ConversationAiSummaryService;
use App\Services\Mail\InstanceMailService;
use App\Services\Notifications\PortalNotificationService;
use App\Services\Onboarding\OnboardingManager;
use App\Services\WhatsApp\AutomationSettingsService;
use App\Services\WhatsApp\EvolutionGoConnectionStateService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class WhatsappInstanceController extends Controller
{
    public function __construct(
        private readonly InstanceMailService $instanceMailService,
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly PortalNotificationService $portalNotificationService,
        private readonly AutomationSettingsService $settingsService,
        private readonly ConversationAiSummaryService $conversationAiSummaryService,
        private readonly OnboardingManager $onboardingManager,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $organization = $this->resolveOrganization($request);

        if (! $organization) {
            return redirect('/')->with('error', 'Crie uma organização antes de configurar o WhatsApp.');
        }

        $instances = WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->latest()
            ->paginate(20);

        return view('settings.whatsapp-instances.index', [
            'instances' => $instances,
            'metaAllowed' => $this->onboardingManager->providerAllowed($organization, 'whatsapp_meta'),
            'evolutionAllowed' => $this->onboardingManager->providerAllowed($organization, 'evolution'),
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $organization = $this->resolveOrganization($request);

        if (! $organization) {
            return redirect('/')->with('error', 'Crie uma organização antes de configurar o WhatsApp.');
        }
        $this->assertProviderAllowed($organization, 'evolution_go');

        return view('settings.whatsapp-instances.form', [
            'instance' => new WhatsappInstance([
                'provider' => 'evolution_go',
                'status' => 'pending',
                'is_active' => true,
                'settings' => AutomationSettingsService::defaultSettings(),
            ]),
            'isEdit' => false,
            'aiSettings' => $this->conversationAiSummaryService->resolveAiSettings(null),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $organization = $this->resolveOrganization($request);
        abort_unless($organization, 422, 'Organizacao nao encontrada.');

        $validated = $this->validateInstance($request, $organization);
        $this->assertProviderAllowed($organization, (string) $validated['provider']);
        $validated['settings'] = $this->buildSettings($request);
        $validated = $this->withoutSettingFields($validated);

        WhatsappInstance::query()->create($validated + [
            'organization_id' => $organization->id,
        ]);

        return redirect()
            ->route('settings.whatsapp-instances.index')
            ->with('success', 'Instancia WhatsApp cadastrada com sucesso.');
    }

    public function destroy(Request $request, WhatsappInstance $instance): RedirectResponse|JsonResponse
    {
        $this->authorizeOrganization($request, $instance);
        $data = $request->validate([
            'confirmation' => ['required', 'in:remove'],
            'return_to' => ['nullable', 'in:onboarding'],
        ]);
        $redirect = ($data['return_to'] ?? null) === 'onboarding'
            ? route('onboarding.show') : route('settings.whatsapp-instances.index');
        $lock = Cache::lock('whatsapp-onboarding:'.$instance->organization_id, 30);
        if (! $lock->get()) {
            $message = 'Há uma conexão em andamento. Aguarde a conclusão antes de remover o canal.';

            return $request->expectsJson()
                ? response()->json(['message' => $message, 'code' => 'connection_in_progress'], 409)
                : redirect($redirect)->with('error', $message);
        }
        try {
            DB::transaction(function () use ($instance, $request) {
                $current = WhatsappInstance::query()->where('organization_id', $instance->organization_id)
                    ->whereKey($instance->id)->lockForUpdate()->firstOrFail();
                if (! $current->is_active) {
                    return;
                }
                // Physical deletion cascades into conversations/messages. Preserve the record and transport identity.
                $current->forceFill(['is_active' => false])->save();
                $this->onboardingManager->channelEvent($current->organization, $request->user(), 'onboarding.channel_removed',
                    $current->isCloudApiProvider() ? 'whatsapp_meta' : 'evolution', ['instance_id' => $current->id, 'status' => 'inactive']);
            });
        } finally {
            $lock->release();
        }

        return redirect($redirect)->with('success', 'Canal removido do FeliTalk. Histórico preservado; a sessão no provider não foi desconectada.');
    }

    public function edit(Request $request, WhatsappInstance $instance): View
    {
        $this->authorizeOrganization($request, $instance);

        return view('settings.whatsapp-instances.form', [
            'instance' => $instance,
            'isEdit' => true,
            'aiSettings' => $this->conversationAiSummaryService->resolveAiSettings($instance),
        ]);
    }

    public function update(Request $request, WhatsappInstance $instance): RedirectResponse
    {
        $this->authorizeOrganization($request, $instance);
        $organization = $instance->organization;

        $validated = $this->validateInstance($request, $organization, $instance);
        $this->assertProviderAllowed($organization, (string) $validated['provider']);

        if (blank($validated['api_key'] ?? null)) {
            unset($validated['api_key']);
        }

        if (blank($validated['mail_password'] ?? null)) {
            unset($validated['mail_password']);
        }

        if (blank($validated['mail_api_key'] ?? null)) {
            unset($validated['mail_api_key']);
        }

        if (blank($validated['mail_api_url'] ?? null)) {
            unset($validated['mail_api_url']);
        }

        if (blank($validated['ai_api_key'] ?? null)) {
            unset($validated['ai_api_key']);
        }

        if (blank($validated['ai_base_url'] ?? null)) {
            unset($validated['ai_base_url']);
        }

        $validated['settings'] = $this->buildSettings($request, $instance);
        $validated = $this->withoutSettingFields($validated);

        $instance->update($validated);

        return redirect()
            ->route('settings.whatsapp-instances.index')
            ->with('success', 'Instancia WhatsApp atualizada com sucesso.');
    }

    private function assertProviderAllowed(Organization $organization, string $provider): void
    {
        $feature = $provider === 'whatsapp_cloud_api' ? 'whatsapp_meta' : 'evolution';
        try {
            $this->onboardingManager->assertProviderAllowed($organization, $feature);
        } catch (\RuntimeException $exception) {
            throw ValidationException::withMessages(['provider' => $exception->getMessage()]);
        }
    }

    public function test(Request $request, WhatsappInstance $instance): RedirectResponse
    {
        $this->authorizeOrganization($request, $instance);

        $requiredFields = $instance->isCloudApiProvider()
            ? ['name', 'provider', 'instance_key', 'base_url']
            : ['name', 'provider', 'instance_key', 'base_url', 'api_key'];

        $missing = collect($requiredFields)
            ->filter(fn (string $field) => blank($instance->{$field}))
            ->values();

        if ($instance->isCloudApiProvider() && ! $instance->hasCloudApiCredentials()) {
            $missing = $missing
                ->merge(collect([
                    $instance->cloudApiAccessToken() ? null : 'cloud_api_access_token',
                    $instance->cloudApiPhoneNumberId() ? null : 'cloud_api_phone_number_id',
                ])->filter())
                ->values();
        }

        if ($missing->isNotEmpty()) {
            return redirect()
                ->route('settings.whatsapp-instances.index')
                ->with('error', 'Preencha os campos obrigatorios antes de testar: '.$missing->implode(', ').'.');
        }

        try {
            $result = $instance->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->testInstanceConnection($instance)
                : $this->evolutionGoService->testInstanceConnection($instance);
        } catch (Throwable $exception) {
            if (($instance->settings['driver'] ?? null) !== 'evolution_go_native') {
                $instance->forceFill(['status' => 'error'])->save();
            }
            Log::warning('WhatsApp instance connection test failed.', [
                'instance_id' => $instance->id,
                'organization_id' => $instance->organization_id,
                'provider' => $instance->provider,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            if ($instance->isCloudApiProvider()) {
                return redirect()
                    ->route('settings.whatsapp-instances.index')
                    ->with('error', 'Nao foi possivel testar a instancia da Cloud API agora. Confira base URL, token e phone number ID.');
            }

            return redirect()
                ->route('settings.whatsapp-instances.index')
                ->with('error', 'Não foi possível testar a instância agora. Confira a URL da Evolution, porta, firewall e credenciais da integração.');
        }

        if (! ($result['ok'] ?? false)) {
            if (($instance->settings['driver'] ?? null) !== 'evolution_go_native') {
                $instance->forceFill(['status' => 'error'])->save();
            }
            Log::warning('WhatsApp instance provider test returned failure.', [
                'instance_id' => $instance->id,
                'organization_id' => $instance->organization_id,
                'provider' => $instance->provider,
                'status' => $result['status'] ?? null,
                'endpoint' => $result['endpoint'] ?? null,
            ]);
            if ($instance->isCloudApiProvider()) {
                return redirect()
                    ->route('settings.whatsapp-instances.index')
                    ->with('error', 'Falha no teste real da instancia com a WhatsApp Cloud API. Revise endpoint, token e identificadores configurados.');
            }

            return redirect()
                ->route('settings.whatsapp-instances.index')
                ->with('error', 'Falha no teste real da instância com a Evolution Go. Revise endpoint, status da instância e credenciais configuradas.');
        }

        $updatedSettings = $instance->settings ?? [];

        if ($instance->isCloudApiProvider()) {
            $updatedSettings['cloud_api_last_test_status'] = 'success';
            $updatedSettings['cloud_api_last_test_message'] = 'Conexao validada com sucesso.';
            $updatedSettings['cloud_api_last_test_at'] = now()->toIso8601String();
        }

        $instance->forceFill([
            'status' => $result['instance_status'] ?? 'connected',
            'settings' => $updatedSettings,
        ])->save();

        if ($instance->isEvolutionProvider() && ($instance->settings['driver'] ?? null) === 'evolution_go_native' && $instance->status === 'connected') {
            app(EvolutionGoConnectionStateService::class)->markConnected($instance);
        }

        if ($instance->isCloudApiProvider()) {
            return redirect()
                ->route('settings.whatsapp-instances.index')
                ->with('success', 'Instancia validada com sucesso na WhatsApp Cloud API.'
                    .(filled($result['endpoint'] ?? null) ? ' Endpoint: '.$result['endpoint'].'.' : '')
                );
        }

        return redirect()
            ->route('settings.whatsapp-instances.index')
            ->with('success', 'Instancia validada com sucesso na Evolution Go.'
                .(filled($result['endpoint'] ?? null) ? ' Endpoint: '.$result['endpoint'].'.' : '')
            );
    }

    public function testEmail(Request $request, WhatsappInstance $instance): RedirectResponse
    {
        $this->authorizeOrganization($request, $instance);

        $validated = $request->validate([
            'test_email_recipient' => ['required', 'email'],
        ]);

        if (! $this->instanceMailService->isConfigured($instance)) {
            return back()->with('error', 'Configure e salve os dados do Brevo antes de testar o envio.');
        }

        if (! $this->instanceMailService->safelySendTestEmail($instance, $validated['test_email_recipient'])) {
            return back()->with('error', 'Não foi possível confirmar o envio do e-mail. Verifique a URL da API, api_key e remetente do Brevo.');
        }

        return back()->with('success', 'E-mail de teste enviado com sucesso para '.$validated['test_email_recipient'].'.');
    }

    public function testPortalNotification(Request $request, WhatsappInstance $instance): RedirectResponse
    {
        $this->authorizeOrganization($request, $instance);

        $this->portalNotificationService->notifyUsers(
            [$request->user()],
            'Teste de notificacao do portal',
            'Se voce recebeu este aviso, as notificacoes internas e do navegador estao funcionando neste usuario.',
            route('settings.whatsapp-instances.edit', $instance),
            'teste',
            'green',
            [
                'whatsapp_instance_id' => $instance->id,
                'notification_test' => true,
            ]
        );

        return back()
            ->with('success', 'Notificacao de teste enviada para seu usuario no portal.')
            ->with('browser_notification_test', [
                'title' => 'Teste de notificacao do portal',
                'message' => 'Se voce recebeu este aviso, as notificacoes internas e do navegador estao funcionando neste usuario.',
                'url' => route('settings.whatsapp-instances.edit', $instance),
            ]);
    }

    public function testTransferNotification(Request $request, WhatsappInstance $instance): RedirectResponse
    {
        $this->authorizeOrganization($request, $instance);

        $validated = $request->validate([
            'test_notification_phone' => ['required', 'string', 'max:50'],
        ]);

        if (! PhoneNumber::isValid((string) $validated['test_notification_phone'])) {
            throw ValidationException::withMessages([
                'test_notification_phone' => 'Informe um WhatsApp valido. Ex.: 11999999999, 5511999999999 ou +5511999999999.',
            ]);
        }

        $phone = PhoneNumber::normalize($validated['test_notification_phone']);
        $settings = $this->settingsService->resolve($instance);
        $body = $this->renderTransferNotificationPreview(
            (string) ($settings['customer_department_transfer_notification_message'] ?? ''),
            $instance
        );

        try {
            $response = $instance->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText($instance, (string) $phone, $body)
                : $this->evolutionGoService->sendText($instance, (string) $phone, $body);
        } catch (Throwable $exception) {
            Log::warning('WhatsApp transfer notification test failed.', [
                'instance_id' => $instance->id,
                'organization_id' => $instance->organization_id,
                'provider' => $instance->provider,
                'phone' => $phone,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return back()->with('error', 'Nao foi possivel enviar o teste de notificacao via WhatsApp agora.');
        }

        if (! ($response['ok'] ?? false)) {
            return back()->with('error', $instance->isCloudApiProvider()
                ? 'A WhatsApp Cloud API retornou erro ao enviar o teste de notificacao via WhatsApp.'
                : 'A Evolution Go retornou erro ao enviar o teste de notificacao via WhatsApp.');
        }

        return back()->with('success', 'Teste de notificacao via WhatsApp enviado para '.$phone.'.');
    }

    public function testAiSummary(Request $request, WhatsappInstance $instance): RedirectResponse|JsonResponse
    {
        $this->authorizeOrganization($request, $instance);

        $result = $this->conversationAiSummaryService->testConnection($instance);

        $instance->forceFill([
            'settings' => array_merge($instance->settings ?? [], [
                'ai_last_test_status' => $result['ok'] ? 'success' : 'error',
                'ai_last_test_message' => $result['message'],
                'ai_last_test_model' => $result['model'] ?? null,
                'ai_last_test_at' => now()->toIso8601String(),
            ]),
        ])->save();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => (bool) $result['ok'],
                'message' => $result['message'],
                'model' => $result['model'] ?? null,
                'credential_source' => $result['credential_source'] ?? null,
                'tested_at' => now()->format('d/m/Y H:i'),
                'ready' => true,
            ], $result['ok'] ? 200 : 422);
        }

        return back()->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? ($result['message'].(filled($result['model'] ?? null) ? ' Modelo: '.$result['model'].'.' : ''))
                : $result['message']
        );
    }

    private function validateInstance(Request $request, Organization $organization, ?WhatsappInstance $instance = null): array
    {
        $provider = (string) $request->input('provider', 'evolution_go');
        $requiresCloudApiAppSecret = $provider === 'whatsapp_cloud_api' && (! $instance || ! $instance->cloudApiAppSecret());
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'provider' => ['required', 'string', 'max:50'],
            'instance_key' => [
                'required',
                'string',
                'max:255',
                Rule::unique('whatsapp_instances', 'instance_key')
                    ->where('organization_id', $organization->id)
                    ->ignore($instance?->id),
            ],
            'base_url' => ['required', 'url', 'max:255'],
            'api_key' => [$provider === 'whatsapp_cloud_api' || $instance ? 'nullable' : 'required', 'string', 'max:4000'],
            'phone_number' => ['nullable', 'string', 'max:50'],
            'status' => ['required', Rule::in(['pending', 'connected', 'disconnected', 'error'])],
            'is_active' => ['nullable', 'boolean'],
            'auto_reply_enabled' => ['nullable', 'boolean'],
            'reduce_redundant_reception_messages' => ['sometimes', 'boolean'],
            'auto_reply_message' => ['nullable', 'string', 'max:2000'],
            'auto_reply_cooldown_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'closing_message_enabled' => ['nullable', 'boolean'],
            'closing_message' => ['nullable', 'string', 'max:2000'],
            'reopen_department_menu_enabled' => ['nullable', 'boolean'],
            'reopen_department_menu_intro' => ['nullable', 'string', 'max:2000'],
            'reopen_department_confirmation_message' => ['nullable', 'string', 'max:2000'],
            'keyword_routing_enabled' => ['nullable', 'boolean'],
            'keyword_routing_rules' => ['nullable', 'string', 'max:6000'],
            'internal_service_enabled' => ['nullable', 'boolean'],
            'internal_service_audience_prompt' => ['nullable', 'string', 'max:2000'],
            'internal_service_registration_prompt' => ['nullable', 'string', 'max:2000'],
            'internal_service_invalid_registration_message' => ['nullable', 'string', 'max:2000'],
            'internal_service_menu_intro' => ['nullable', 'string', 'max:2000'],
            'internal_service_confirmation_message' => ['nullable', 'string', 'max:2000'],
            'customer_department_transfer_notification_enabled' => ['nullable', 'boolean'],
            'customer_department_transfer_notification_message' => ['nullable', 'string', 'max:2000'],
            'ai_summary_enabled' => ['nullable', 'boolean'],
            'ai_summary_trigger' => ['nullable', Rule::in(['on_transfer', 'disabled'])],
            'ai_summary_model' => ['nullable', Rule::in(array_keys(AutomationSettingsService::aiSummaryModels()))],
            'ai_base_url' => ['nullable', 'url', 'max:255'],
            'ai_api_key' => ['nullable', 'string', 'max:4000'],
            'send_timeout_seconds' => ['nullable', 'integer', 'min:5', 'max:120'],
            'custom_message_variables' => ['nullable', 'string', 'max:6000'],
            'message_template_profile' => ['nullable', Rule::in(array_keys(AutomationSettingsService::templateProfiles()))],
            'mail_notifications_enabled' => ['nullable', 'boolean'],
            'mail_transport' => ['nullable', Rule::in(['smtp', 'api'])],
            'mail_from_name' => ['nullable', 'string', 'max:255'],
            'mail_from_address' => ['nullable', 'email', 'max:255'],
            'mail_host' => ['nullable', 'string', 'max:255'],
            'mail_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'mail_scheme' => ['nullable', Rule::in(['smtp', 'smtps'])],
            'mail_username' => ['nullable', 'string', 'max:255'],
            'mail_password' => ['nullable', 'string', 'max:4000'],
            'mail_api_key' => ['nullable', 'string', 'max:4000'],
            'mail_api_url' => ['nullable', 'url', 'max:255'],
            'cloud_api_access_token' => ['nullable', 'string', 'max:4000'],
            'cloud_api_phone_number_id' => ['nullable', 'string', 'max:255'],
            'cloud_api_business_account_id' => ['nullable', 'string', 'max:255'],
            'cloud_api_verify_token' => ['nullable', 'string', 'max:255'],
            'cloud_api_app_secret' => [$requiresCloudApiAppSecret ? 'required' : 'nullable', 'string', 'max:4000'],
            'cloud_api_webhook_url' => ['nullable', 'url', 'max:255'],
            'cloud_api_version' => ['nullable', 'string', 'max:30'],
        ], $this->cloudApiValidationMessages($provider, $instance)) + [
            'is_active' => false,
            'mail_notifications_enabled' => false,
            'mail_transport' => 'smtp',
        ];

        if ($provider === 'whatsapp_cloud_api' && blank($validated['api_key'] ?? null)) {
            $validated['api_key'] = '';
        }

        if ($instance?->isMetaManagedCloudApi()) {
            $validated['provider'] = $instance->provider;
            $validated['instance_key'] = $instance->instance_key;
            $validated['base_url'] = $instance->base_url;
            $validated['phone_number'] = $instance->phone_number;
            $validated['status'] = $instance->status;
            $validated['is_active'] = $instance->is_active;
            $validated['api_key'] = '';
        }

        return $validated;
    }

    private function buildSettings(Request $request, ?WhatsappInstance $instance = null): array
    {
        $settings = array_merge(AutomationSettingsService::defaultSettings(), $instance?->settings ?? []);

        $settings['auto_reply_enabled'] = $request->boolean('auto_reply_enabled');
        if ($request->has('reduce_redundant_reception_messages')) {
            $settings['reduce_redundant_reception_messages'] = $request->boolean('reduce_redundant_reception_messages');
        }
        $settings['auto_reply_message'] = $request->filled('auto_reply_message')
            ? $request->string('auto_reply_message')->toString()
            : AutomationSettingsService::DEFAULT_AUTO_REPLY_MESSAGE;
        $settings['auto_reply_cooldown_minutes'] = max(0, $request->integer('auto_reply_cooldown_minutes', AutomationSettingsService::DEFAULT_AUTO_REPLY_COOLDOWN_MINUTES));
        $settings['closing_message_enabled'] = $request->boolean('closing_message_enabled');
        $settings['closing_message'] = $request->filled('closing_message')
            ? $request->string('closing_message')->toString()
            : AutomationSettingsService::DEFAULT_CLOSING_MESSAGE;
        $settings['reopen_department_menu_enabled'] = $request->boolean('reopen_department_menu_enabled');
        $settings['reopen_department_menu_intro'] = $request->filled('reopen_department_menu_intro')
            ? $request->string('reopen_department_menu_intro')->toString()
            : AutomationSettingsService::DEFAULT_REOPEN_DEPARTMENT_MENU_INTRO;
        $settings['reopen_department_confirmation_message'] = $request->filled('reopen_department_confirmation_message')
            ? $request->string('reopen_department_confirmation_message')->toString()
            : AutomationSettingsService::DEFAULT_REOPEN_DEPARTMENT_CONFIRMATION_MESSAGE;
        $settings['keyword_routing_enabled'] = $request->boolean('keyword_routing_enabled');
        $settings['keyword_routing_rules'] = $request->filled('keyword_routing_rules')
            ? $request->string('keyword_routing_rules')->toString()
            : AutomationSettingsService::DEFAULT_KEYWORD_ROUTING_RULES;
        $settings['internal_service_enabled'] = $request->boolean('internal_service_enabled');
        $settings['internal_service_audience_prompt'] = $request->filled('internal_service_audience_prompt')
            ? $request->string('internal_service_audience_prompt')->toString()
            : AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_AUDIENCE_PROMPT;
        $settings['internal_service_registration_prompt'] = $request->filled('internal_service_registration_prompt')
            ? $request->string('internal_service_registration_prompt')->toString()
            : AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_REGISTRATION_PROMPT;
        $settings['internal_service_invalid_registration_message'] = $request->filled('internal_service_invalid_registration_message')
            ? $request->string('internal_service_invalid_registration_message')->toString()
            : AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_INVALID_REGISTRATION_MESSAGE;
        $settings['internal_service_menu_intro'] = $request->filled('internal_service_menu_intro')
            ? $request->string('internal_service_menu_intro')->toString()
            : AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_MENU_INTRO;
        $settings['internal_service_confirmation_message'] = $request->filled('internal_service_confirmation_message')
            ? $request->string('internal_service_confirmation_message')->toString()
            : AutomationSettingsService::DEFAULT_INTERNAL_SERVICE_CONFIRMATION_MESSAGE;
        $settings['customer_department_transfer_notification_enabled'] = $request->boolean('customer_department_transfer_notification_enabled');
        $settings['customer_department_transfer_notification_message'] = $request->filled('customer_department_transfer_notification_message')
            ? $request->string('customer_department_transfer_notification_message')->toString()
            : AutomationSettingsService::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE;
        $settings['ai_summary_enabled'] = $request->boolean('ai_summary_enabled');
        $settings['ai_summary_trigger'] = $request->string('ai_summary_trigger', AutomationSettingsService::DEFAULT_AI_SUMMARY_TRIGGER)->toString();
        $settings['ai_summary_model'] = $request->string('ai_summary_model', AutomationSettingsService::DEFAULT_AI_SUMMARY_MODEL)->toString();
        $metaManaged = $instance?->isMetaManagedCloudApi() ?? false;
        if (! $metaManaged) {
            $settings['cloud_api_access_token'] = $request->filled('cloud_api_access_token')
                ? $this->encryptCloudApiSecret($request->string('cloud_api_access_token')->toString())
                : (($instance?->settings['cloud_api_access_token'] ?? null));
            $settings['cloud_api_phone_number_id'] = $request->filled('cloud_api_phone_number_id')
                ? $request->string('cloud_api_phone_number_id')->toString()
                : null;
            $settings['cloud_api_business_account_id'] = $request->filled('cloud_api_business_account_id')
                ? $request->string('cloud_api_business_account_id')->toString()
                : null;
            $settings['cloud_api_verify_token'] = $request->filled('cloud_api_verify_token')
                ? $request->string('cloud_api_verify_token')->toString()
                : (($instance?->settings['cloud_api_verify_token'] ?? null));
            $settings['cloud_api_app_secret'] = $request->filled('cloud_api_app_secret')
                ? $this->encryptCloudApiSecret($request->string('cloud_api_app_secret')->toString())
                : (($instance?->settings['cloud_api_app_secret'] ?? null));
            $settings['cloud_api_webhook_url'] = $request->filled('cloud_api_webhook_url')
                ? $request->string('cloud_api_webhook_url')->toString()
                : route('webhooks.whatsapp-cloud-api');
            $settings['cloud_api_version'] = $request->filled('cloud_api_version')
                ? trim($request->string('cloud_api_version')->toString())
                : (($instance?->settings['cloud_api_version'] ?? 'v23.0'));
        }
        $settings['send_timeout_seconds'] = min(120, max(5, $request->integer('send_timeout_seconds', AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $settings['custom_message_variables'] = $request->filled('custom_message_variables')
            ? $request->string('custom_message_variables')->toString()
            : AutomationSettingsService::DEFAULT_CUSTOM_MESSAGE_VARIABLES;
        $settings['message_template_profile'] = $request->string('message_template_profile', AutomationSettingsService::DEFAULT_TEMPLATE_PROFILE)->toString();

        return $settings;
    }

    private function withoutSettingFields(array $validated): array
    {
        unset(
            $validated['auto_reply_enabled'],
            $validated['reduce_redundant_reception_messages'],
            $validated['auto_reply_message'],
            $validated['auto_reply_cooldown_minutes'],
            $validated['closing_message_enabled'],
            $validated['closing_message'],
            $validated['reopen_department_menu_enabled'],
            $validated['reopen_department_menu_intro'],
            $validated['reopen_department_confirmation_message'],
            $validated['keyword_routing_enabled'],
            $validated['keyword_routing_rules'],
            $validated['internal_service_enabled'],
            $validated['internal_service_audience_prompt'],
            $validated['internal_service_registration_prompt'],
            $validated['internal_service_invalid_registration_message'],
            $validated['internal_service_menu_intro'],
            $validated['internal_service_confirmation_message'],
            $validated['customer_department_transfer_notification_enabled'],
            $validated['customer_department_transfer_notification_message'],
            $validated['ai_summary_enabled'],
            $validated['ai_summary_trigger'],
            $validated['ai_summary_model'],
            $validated['cloud_api_access_token'],
            $validated['cloud_api_phone_number_id'],
            $validated['cloud_api_business_account_id'],
            $validated['cloud_api_verify_token'],
            $validated['cloud_api_app_secret'],
            $validated['cloud_api_webhook_url'],
            $validated['cloud_api_version'],
            $validated['send_timeout_seconds'],
            $validated['custom_message_variables'],
            $validated['message_template_profile']
        );

        return $validated;
    }

    private function resolveOrganization(Request $request): ?Organization
    {
        if ($request->user()?->organization_id) {
            return Organization::query()->find($request->user()->organization_id);
        }

        return null;
    }

    private function authorizeOrganization(Request $request, WhatsappInstance $instance): void
    {
        $organization = $this->resolveOrganization($request);

        abort_unless(
            $request->user()?->canManageWhatsappInstances()
                && $organization
                && $instance->organization_id === $organization->id,
            403
        );
    }

    private function renderTransferNotificationPreview(string $template, WhatsappInstance $instance): string
    {
        return strtr($template !== '' ? $template : AutomationSettingsService::DEFAULT_CUSTOMER_DEPARTMENT_TRANSFER_NOTIFICATION_MESSAGE, [
            '{department}' => 'Secretaria',
            '{contact_name}' => 'Cliente de teste',
            '{organization_name}' => $instance->organization->name ?? 'nossa organizacao',
        ]);
    }

    private function cloudApiValidationMessages(string $provider, ?WhatsappInstance $instance): array
    {
        if ($provider !== 'whatsapp_cloud_api') {
            return [];
        }

        $requiresSecret = ! $instance || ! $instance->cloudApiAppSecret();

        if (! $requiresSecret) {
            return [];
        }

        return [
            'cloud_api_app_secret.required' => 'Informe o app secret da WhatsApp Cloud API para validar a assinatura do webhook.',
        ];
    }

    private function encryptCloudApiSecret(string $value): string
    {
        return 'enc::'.Crypt::encryptString(trim($value));
    }
}
