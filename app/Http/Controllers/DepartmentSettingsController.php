<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\DepartmentPaymentProduct;
use App\Models\Organization;
use App\Services\Payments\AbacatePayService;
use App\Services\Payments\AsaasService;
use App\Services\Payments\PagBankConnectService;
use App\Services\Payments\PagBankService;
use App\Services\Payments\PaymentProviderChargeException;
use App\Support\BrazilianMoney;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DepartmentSettingsController extends Controller
{
    public function __construct(
        private readonly AbacatePayService $abacatePayService,
        private readonly AsaasService $asaasService,
        private readonly PagBankService $pagBankService,
        private readonly PagBankConnectService $pagBankConnectService,
    ) {}

    public function index(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $user = $request->user();
        $scopedDepartmentEditorAccess = (bool) ($user && ! $user->hasGlobalManagementAccess() && $user->managesAnyDepartment());
        $manageableDepartmentIds = $scopedDepartmentEditorAccess
            ? $user->managedDepartmentIds($organization->id)
            : [];

        return view('settings.departments.index', [
            'departments' => Department::query()
                ->with('parentDepartment')
                ->where('organization_id', $organization->id)
                ->when(
                    $manageableDepartmentIds !== [],
                    fn ($query) => $query->whereIn('id', $manageableDepartmentIds)
                )
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(),
            'scopedDepartmentEditorAccess' => $scopedDepartmentEditorAccess,
        ]);
    }

    public function create(Request $request): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($request->user()?->hasGlobalManagementAccess(), 403);

        return view('settings.departments.form', [
            'department' => new Department([
                'is_active' => true,
                'is_public_entry' => true,
                'is_internal_entry' => false,
                'is_ticket_department' => false,
                'show_attendant_name_on_messages' => true,
            ]),
            'parents' => $this->parentOptions($organization->id),
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->defaultBusinessHours(),
            'isEdit' => false,
            'scopedDepartmentEditorAccess' => false,
            'pagBankConnectConfigured' => false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($request->user()?->hasGlobalManagementAccess(), 403);
        $validated = $this->validateDepartment($request, $organization);

        $department = Department::query()->create($validated + [
            'organization_id' => $organization->id,
        ]);

        $this->syncPaymentProducts($department, $request, $organization->id);
        $this->syncBusinessHours($department, $request, $organization->id);

        return redirect()->route('settings.departments.index')->with('success', 'Departamento cadastrado com sucesso.');
    }

    public function edit(Request $request, Department $department): View|RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scopedDepartmentEditorAccess = $this->hasScopedDepartmentEditorAccess($request, $department, $organization->id);
        abort_unless(
            $department->organization_id === $organization->id
            && ($request->user()?->hasGlobalManagementAccess() || $scopedDepartmentEditorAccess),
            403
        );

        return view('settings.departments.form', [
            'department' => $department->load(['businessHours', 'paymentProducts']),
            'parents' => $this->parentOptions($organization->id, $department->id),
            'weekDays' => $this->weekDays(),
            'businessHours' => $this->existingBusinessHours($department),
            'isEdit' => true,
            'scopedDepartmentEditorAccess' => $scopedDepartmentEditorAccess,
            'pagBankConnectConfigured' => $this->pagBankConnectServiceConfigured($department),
            'pagBankConnectApplication' => $this->pagBankConnectService->applicationSummary($department),
        ]);
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scopedDepartmentEditorAccess = $this->hasScopedDepartmentEditorAccess($request, $department, $organization->id);
        abort_unless(
            $department->organization_id === $organization->id
            && ($request->user()?->hasGlobalManagementAccess() || $scopedDepartmentEditorAccess),
            403
        );

        $validated = $this->validateDepartment($request, $organization, $department);

        if ($scopedDepartmentEditorAccess) {
            $department->update($this->scopedDepartmentEditableAttributes($validated));
            $this->syncBusinessHours($department, $request, $organization->id);
        } else {
            $department->update($validated);
            $this->syncPaymentProducts($department, $request, $organization->id);
            $this->syncBusinessHours($department, $request, $organization->id);
        }

        if ($request->boolean('open_payment_modal')) {
            return redirect()
                ->route('settings.departments.edit', ['department' => $department, 'open_payment_modal' => 1])
                ->with('success', 'Provider atualizado. A configuração correspondente foi aberta.');
        }

        return redirect()->route('settings.departments.index')->with('success', 'Departamento atualizado com sucesso.');
    }

    public function testPaymentProvider(Request $request, Department $department): RedirectResponse|JsonResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        $scopedDepartmentEditorAccess = $this->hasScopedDepartmentEditorAccess($request, $department, $organization->id);
        abort_unless(
            $department->organization_id === $organization->id
            && ($request->user()?->hasGlobalManagementAccess() || $scopedDepartmentEditorAccess),
            403
        );

        abort_unless($request->user()?->hasGlobalManagementAccess(), 403);

        $provider = (string) ($department->payment_provider ?? '');

        $result = match ($provider) {
            'asaas' => $this->asaasService->testConnection($department),
            'abacatepay' => $this->abacatePayService->testConnection($department),
            'pagbank' => $this->pagBankService->testConnection($department),
            default => null,
        };

        if ($result === null) {
            return back()->with('error', 'Provider de pagamento nao suportado para teste no momento.');
        }

        $settings = $department->payment_settings ?? [];
        $settings['last_test_status'] = $result['ok'] ? 'success' : 'error';
        $settings['last_test_at'] = now()->toIso8601String();
        $settings['last_test_http_status'] = $result['status'] ?? null;
        $settings['last_test_message'] = (string) ($result['message'] ?? ($result['ok']
            ? 'Conexao validada com sucesso.'
            : 'Falha ao validar a comunicacao com o provider.'));

        if ($result['ok']) {
            $settings['validated_at'] = now()->toIso8601String();
            if (filled($result['card_public_key'] ?? null)) {
                $settings['card_public_key'] = (string) $result['card_public_key'];
                $settings['card_public_key_created_at'] = $result['card_public_key_created_at'] ?? null;
            }
        } else {
            $settings['validated_at'] = null;

            Log::warning('Department payment provider validation failed.', [
                'department_id' => $department->id,
                'organization_id' => $department->organization_id,
                'provider' => $department->payment_provider,
                'status' => $result['status'] ?? null,
                'endpoint' => $result['endpoint'] ?? null,
                'response' => $result['body'] ?? null,
                'message' => $result['message'] ?? null,
            ]);
        }

        $department->forceFill([
            'payment_settings' => $settings,
        ])->save();

        return back()->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? 'Comunicacao com o provider de pagamento validada com sucesso.'
                : 'Falha ao validar a comunicacao com o provider de pagamento. '.($result['message'] ?? '')
        );
    }

    public function configurePaymentWebhook(Request $request, Department $department): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless($department->organization_id === $organization->id && $request->user()?->hasGlobalManagementAccess(), 403);
        abort_unless($department->payment_provider === 'asaas', 422);

        try {
            $result = $this->asaasService->configureWebhook($department);
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $settings = $department->payment_settings ?? [];
        $settings['webhook_id'] = $result['id'];
        $settings['webhook_configured_at'] = now()->toIso8601String();
        $department->update(['payment_settings' => $settings]);

        return back()->with('success', 'Confirmação automática de pagamentos configurada com sucesso.');
    }

    public function testPaymentCard(Request $request, Department $department): RedirectResponse
    {
        $organization = $this->resolveAuthorizedOrganization($request);
        abort_unless(
            $department->organization_id === $organization->id
            && $request->user()?->hasGlobalManagementAccess(),
            403
        );

        if ((string) ($department->payment_provider ?? '') !== 'pagbank') {
            return back()->with('error', 'O teste de cartao esta disponivel apenas para o provider PagBank.');
        }

        if (! $department->paymentProviderIsValidated()) {
            return back()->with('error', 'Valide a comunicacao com o provider antes de testar cartao.');
        }

        if (! $department->paymentMethodEnabled('credit_card')) {
            return back()->with('error', 'Habilite cartao de credito nas configuracoes do PagBank antes de testar.');
        }

        $validated = $request->validate([
            'card_test_payer_name' => ['required', 'string', 'max:255'],
            'card_test_payer_email' => ['required', 'email', 'max:255'],
            'card_test_payer_phone' => ['required', 'string', 'max:20'],
            'card_test_payer_tax_id' => ['required', 'string', 'max:20'],
            'card_test_holder_name' => ['required', 'string', 'max:255'],
            'card_test_holder_tax_id' => ['required', 'string', 'max:20'],
            'card_test_encrypted' => ['required', 'string', 'max:12000'],
            'card_test_installments' => ['nullable', 'integer', 'min:1', 'max:12'],
            'card_test_amount' => ['required', 'string', 'max:20'],
            'card_test_description' => ['required', 'string', 'max:255'],
        ]);

        try {
            $result = $this->pagBankService->testCreditCardCharge($department, [
                'payer_name' => trim((string) $validated['card_test_payer_name']),
                'payer_email' => trim((string) $validated['card_test_payer_email']),
                'payer_phone' => trim((string) $validated['card_test_payer_phone']),
                'payer_tax_id' => trim((string) $validated['card_test_payer_tax_id']),
                'holder_name' => trim((string) $validated['card_test_holder_name']),
                'holder_tax_id' => trim((string) $validated['card_test_holder_tax_id']),
                'encrypted_card' => trim((string) $validated['card_test_encrypted']),
                'installments' => (int) ($validated['card_test_installments'] ?? 1),
                'amount' => BrazilianMoney::parseToCents($validated['card_test_amount']),
                'description' => trim((string) $validated['card_test_description']),
                'capture' => (bool) (($department->payment_settings ?? [])['credit_card_capture'] ?? true),
            ]);

            $settings = $department->payment_settings ?? [];
            $settings['last_card_test_status'] = $result['ok'] ? 'success' : 'error';
            $settings['last_card_test_at'] = now()->toIso8601String();
            $settings['last_card_test_message'] = (string) ($result['message'] ?? 'Teste executado.');
            $settings['last_card_test_charge_status'] = $result['charge_status'] ?? null;

            $department->forceFill([
                'payment_settings' => $settings,
            ])->save();

            return back()->with(
                $result['ok'] ? 'success' : 'error',
                $result['message'] ?? 'Teste de cartao executado.'
            );
        } catch (PaymentProviderChargeException $exception) {
            Log::warning('Department PagBank card test failed.', [
                'department_id' => $department->id,
                'organization_id' => $department->organization_id,
                'provider' => $department->payment_provider,
                'status' => $exception->status,
                'endpoint' => $exception->endpoint,
                'response' => $exception->body,
                'message' => $exception->getMessage(),
            ]);

            return back()->with('error', $exception->getMessage());
        }
    }

    private function resolveAuthorizedOrganization(Request $request): Organization
    {
        $user = $request->user();
        abort_unless($user && $user->canManageDepartmentVariables(), 403);

        return Organization::query()->findOrFail($user->organization_id);
    }

    private function validateDepartment(Request $request, Organization $organization, ?Department $department = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('departments', 'slug')
                    ->where('organization_id', $organization->id)
                    ->ignore($department?->id),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'initial_message' => ['nullable', 'string', 'max:2000'],
            'notification_email' => ['nullable', 'email', 'max:255'],
            'hierarchy_name' => ['nullable', 'string', 'max:255'],
            'parent_department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where('organization_id', $organization->id),
            ],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
            'is_public_entry' => ['nullable', 'boolean'],
            'is_internal_entry' => ['nullable', 'boolean'],
            'is_ticket_department' => ['nullable', 'boolean'],
            'show_attendant_name_on_messages' => ['nullable', 'boolean'],
            'payment_enabled' => ['nullable', 'boolean'],
            'event_table_sales_enabled' => ['nullable', 'boolean'],
            'payment_provider' => ['nullable', Rule::in(['abacatepay', 'pagbank', 'asaas'])],
            'payment_api_key' => ['nullable', 'string', 'max:4000'],
            'payment_webhook_secret' => ['nullable', 'string', 'max:255'],
            'payment_base_url' => [
                Rule::excludeIf(fn () => ! $request->boolean('payment_enabled')),
                'nullable',
                'url',
                'max:255',
            ],
            'payment_environment' => ['nullable', Rule::in(['production', 'sandbox'])],
            'payment_expires_in' => ['nullable', 'integer', 'min:300', 'max:86400'],
            'payment_default_amount' => ['nullable', 'string', 'max:20'],
            'payment_default_description' => ['nullable', 'string', 'max:255'],
            'payment_initial_message' => ['nullable', 'string', 'max:2000'],
            'payment_pix_enabled' => ['nullable', 'boolean'],
            'payment_credit_card_enabled' => ['nullable', 'boolean'],
            'payment_boleto_enabled' => ['nullable', 'boolean'],
            'payment_fiscal_enabled' => ['nullable', 'boolean'],
            'payment_fiscal_service_code' => ['nullable', 'string', 'max:50'],
            'payment_fiscal_service_name' => ['nullable', 'string', 'max:255'],
            'payment_fiscal_service_description' => ['nullable', 'string', 'max:1000'],
            'payment_fiscal_observations' => ['nullable', 'string', 'max:1000'],
            'payment_credit_card_capture' => ['nullable', 'boolean'],
            'payment_credit_card_installments_max' => ['nullable', 'integer', 'min:1', 'max:12'],
            'payment_credit_card_soft_descriptor' => ['nullable', 'string', 'max:22'],
            'payment_products' => ['nullable', 'array'],
            'payment_products.*.name' => ['nullable', 'string', 'max:255'],
            'payment_products.*.description' => ['nullable', 'string', 'max:1000'],
            'payment_products.*.amount' => ['nullable', 'string', 'max:20'],
            'payment_products.*.requires_student_context' => ['nullable', 'boolean'],
            'payment_products.*.is_active' => ['nullable', 'boolean'],
            'payment_products.*.sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'custom_message_variables' => ['nullable', 'string', 'max:6000'],
            'sla_department_first_response_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'sla_notify_responsible_after_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'sla_notify_attendant_after_minutes' => ['nullable', 'integer', 'min:1', 'max:10080'],
            'business_hours' => ['nullable', 'array'],
            'business_hours.*.is_closed' => ['nullable', 'boolean'],
            'business_hours.*.intervals' => ['nullable', 'array'],
            'business_hours.*.intervals.*.opens_at' => ['nullable', 'date_format:H:i'],
            'business_hours.*.intervals.*.closes_at' => ['nullable', 'date_format:H:i'],
        ]);

        $validated['slug'] = filled($validated['slug'] ?? null)
            ? Str::slug((string) $validated['slug'])
            : Str::slug((string) $validated['name']);
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active');
        $validated['is_public_entry'] = $request->boolean('is_public_entry', true);
        $validated['is_internal_entry'] = $request->boolean('is_internal_entry');
        $validated['is_ticket_department'] = $request->boolean('is_ticket_department');
        $validated['show_attendant_name_on_messages'] = $request->has('show_attendant_name_on_messages')
            ? $request->boolean('show_attendant_name_on_messages')
            : (bool) ($department?->show_attendant_name_on_messages ?? true);
        $validated['payment_enabled'] = $request->boolean('payment_enabled');
        $validated['event_table_sales_enabled'] = $request->boolean('event_table_sales_enabled');
        $validated['payment_provider'] = $validated['payment_enabled']
            ? ($validated['payment_provider'] ?? $department?->payment_provider ?? config('services.payments.default_provider', 'asaas'))
            : null;
        if ($request->boolean('payment_fiscal_enabled')) {
            if ($validated['payment_provider'] !== 'asaas') {
                throw ValidationException::withMessages(['payment_fiscal_enabled' => 'A emissão fiscal automática exige o processamento automático recomendado.']);
            }
            foreach (['payment_fiscal_service_code', 'payment_fiscal_service_name', 'payment_fiscal_service_description'] as $field) {
                if (blank($validated[$field] ?? null)) {
                    throw ValidationException::withMessages([$field => 'Preencha os dados municipais obrigatórios antes de ativar a NFS-e.']);
                }
            }
        }
        $defaultAmountInCents = BrazilianMoney::parseToCents($validated['payment_default_amount'] ?? null);
        $existingPaymentSettings = $department?->payment_settings ?? [];
        $existingCredentials = $department?->payment_credentials ?? [];
        $existingConnectionSettings = array_merge($existingPaymentSettings, $existingCredentials);
        $apiKey = filled($validated['payment_api_key'] ?? null) ? trim((string) $validated['payment_api_key']) : ($existingCredentials['api_key'] ?? $existingPaymentSettings['api_key'] ?? null);
        $webhookSecret = filled($validated['payment_webhook_secret'] ?? null) ? trim((string) $validated['payment_webhook_secret']) : ($existingCredentials['webhook_secret'] ?? $existingPaymentSettings['webhook_secret'] ?? null);
        $provider = $validated['payment_provider'] ?? $department?->payment_provider;
        $environment = $validated['payment_environment'] ?? ($existingPaymentSettings['environment'] ?? 'production');
        $baseUrl = trim((string) ($validated['payment_base_url'] ?? $this->defaultPaymentBaseUrl($provider, $environment)));
        $allowedPaymentHosts = collect([
            parse_url($this->defaultPaymentBaseUrl($provider, 'production'), PHP_URL_HOST),
            parse_url($this->defaultPaymentBaseUrl($provider, 'sandbox'), PHP_URL_HOST),
        ])->filter()->unique();
        if ($validated['payment_enabled']
            && (! in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['https'], true)
                || ! $allowedPaymentHosts->contains(parse_url($baseUrl, PHP_URL_HOST)))) {
            throw ValidationException::withMessages(['payment_base_url' => 'A URL da conta de recebimento não pertence ao serviço e ambiente configurados.']);
        }
        $expiresIn = (int) ($validated['payment_expires_in'] ?? 3600);
        $defaultDescription = trim((string) ($validated['payment_default_description'] ?? ''));
        $initialMessage = trim((string) ($validated['payment_initial_message'] ?? ''));

        $validated['payment_settings'] = $validated['payment_enabled'] && filled($validated['payment_provider'] ?? null)
            ? $this->buildPaymentSettings(
                $validated['payment_provider'],
                [
                    'base_url' => $baseUrl,
                    'environment' => $environment,
                    'expires_in' => $expiresIn,
                    'default_amount' => $defaultAmountInCents,
                    'default_description' => $defaultDescription,
                    'initial_message' => $initialMessage !== '' ? $initialMessage : null,
                    'pix_enabled' => $request->boolean('payment_pix_enabled', true),
                    'credit_card_enabled' => $request->boolean('payment_credit_card_enabled'),
                    'boleto_enabled' => $request->boolean('payment_boleto_enabled'),
                    'fiscal_enabled' => $request->boolean('payment_fiscal_enabled'),
                    'fiscal_service_code' => trim((string) ($validated['payment_fiscal_service_code'] ?? '')),
                    'fiscal_service_name' => trim((string) ($validated['payment_fiscal_service_name'] ?? '')),
                    'fiscal_service_description' => trim((string) ($validated['payment_fiscal_service_description'] ?? '')),
                    'fiscal_observations' => trim((string) ($validated['payment_fiscal_observations'] ?? '')),
                    'credit_card_capture' => $request->boolean('payment_credit_card_capture', true),
                    'credit_card_installments_max' => (int) ($validated['payment_credit_card_installments_max'] ?? 1),
                    'credit_card_soft_descriptor' => filled($validated['payment_credit_card_soft_descriptor'] ?? null)
                        ? trim((string) $validated['payment_credit_card_soft_descriptor'])
                        : null,
                ],
                $existingConnectionSettings,
                $department?->payment_provider,
                $validated['payment_enabled'],
                (bool) ($department?->payment_enabled ?? false)
            )
            : null;
        $validated['payment_credentials'] = $validated['payment_enabled']
            ? array_filter(['api_key' => $apiKey, 'webhook_secret' => $webhookSecret], fn ($value) => filled($value))
            : null;
        $validated['custom_message_variables'] = filled($validated['custom_message_variables'] ?? null)
            ? trim((string) $validated['custom_message_variables'])
            : null;
        $validated['initial_message'] = filled($validated['initial_message'] ?? null)
            ? trim((string) $validated['initial_message'])
            : null;
        $validated['sla_department_first_response_minutes'] = filled($validated['sla_department_first_response_minutes'] ?? null)
            ? (int) $validated['sla_department_first_response_minutes']
            : null;
        $validated['sla_attendant_first_response_minutes'] = $validated['sla_department_first_response_minutes'];
        $validated['sla_notify_responsible_after_minutes'] = filled($validated['sla_notify_responsible_after_minutes'] ?? null)
            ? (int) $validated['sla_notify_responsible_after_minutes']
            : null;
        $validated['sla_notify_attendant_after_minutes'] = filled($validated['sla_notify_attendant_after_minutes'] ?? null)
            ? (int) $validated['sla_notify_attendant_after_minutes']
            : null;

        unset(
            $validated['payment_api_key'],
            $validated['payment_webhook_secret'],
            $validated['payment_base_url'],
            $validated['payment_environment'],
            $validated['payment_expires_in'],
            $validated['payment_default_amount'],
            $validated['payment_default_description'],
            $validated['payment_initial_message'],
            $validated['payment_pix_enabled'],
            $validated['payment_credit_card_enabled'],
            $validated['payment_boleto_enabled'],
            $validated['payment_fiscal_enabled'],
            $validated['payment_fiscal_service_code'],
            $validated['payment_fiscal_service_name'],
            $validated['payment_fiscal_service_description'],
            $validated['payment_fiscal_observations'],
            $validated['payment_credit_card_capture'],
            $validated['payment_credit_card_installments_max'],
            $validated['payment_credit_card_soft_descriptor']
        );

        return $validated;
    }

    private function buildPaymentSettings(
        ?string $provider,
        array $settings,
        array $existingSettings,
        ?string $existingProvider,
        bool $paymentEnabled,
        bool $wasPaymentEnabled
    ): array {
        $providerSettings = $this->filterPaymentSettingsForProvider($provider, $existingSettings);
        $sanitizedSettings = $this->filterPaymentSettingsForProvider($provider, $settings);
        $mergedSettings = array_filter(array_merge($providerSettings, $sanitizedSettings), fn ($value) => $value !== null && $value !== '');

        if ($paymentEnabled && ! $wasPaymentEnabled) {
            $mergedSettings['enabled_at'] = now()->toIso8601String();
        }

        if ($this->paymentConnectionSettingsChanged($provider, $settings, $existingSettings, $existingProvider)) {
            unset(
                $mergedSettings['validated_at'],
                $mergedSettings['last_test_status'],
                $mergedSettings['last_test_at'],
                $mergedSettings['last_test_http_status'],
                $mergedSettings['last_test_message'],
                $mergedSettings['card_public_key'],
                $mergedSettings['card_public_key_created_at'],
                $mergedSettings['last_card_test_status'],
                $mergedSettings['last_card_test_at'],
                $mergedSettings['last_card_test_message'],
                $mergedSettings['last_card_test_charge_status']
            );
        }

        if ($provider === 'pagbank'
            && $existingProvider === 'pagbank'
            && ($settings['environment'] ?? null) !== ($existingSettings['environment'] ?? null)) {
            foreach ([
                'connect_status',
                'connect_access_token',
                'connect_refresh_token',
                'connect_token_expires_at',
                'connect_account_id',
                'connect_connected_at',
                'connect_refreshed_at',
                'connect_scopes',
            ] as $key) {
                unset($mergedSettings[$key]);
            }
        }

        return $mergedSettings;
    }

    private function filterPaymentSettingsForProvider(?string $provider, array $settings): array
    {
        $commonKeys = [
            'base_url',
            'expires_in',
            'default_amount',
            'default_description',
            'initial_message',
            'enabled_at',
            'validated_at',
            'last_test_status',
            'last_test_at',
            'last_test_http_status',
            'last_test_message',
            'payment_started_at',
        ];

        $providerKeys = match ($provider) {
            'abacatepay' => [],
            'asaas' => [
                'environment',
                'pix_enabled',
                'credit_card_enabled',
                'boleto_enabled',
                'fiscal_enabled',
                'fiscal_service_code',
                'fiscal_service_name',
                'fiscal_service_description',
                'fiscal_observations',
                'webhook_id',
                'webhook_configured_at',
            ],
            'pagbank' => [
                'environment',
                'pix_enabled',
                'credit_card_enabled',
                'credit_card_capture',
                'credit_card_installments_max',
                'credit_card_soft_descriptor',
                'card_public_key',
                'card_public_key_created_at',
                'last_card_test_status',
                'last_card_test_at',
                'last_card_test_message',
                'last_card_test_charge_status',
                'connect_status',
                'connect_access_token',
                'connect_refresh_token',
                'connect_token_expires_at',
                'connect_account_id',
                'connect_connected_at',
                'connect_refreshed_at',
                'connect_scopes',
            ],
            default => [],
        };

        return collect(array_merge($commonKeys, $providerKeys))
            ->unique()
            ->filter(fn ($key) => array_key_exists($key, $settings))
            ->mapWithKeys(fn ($key) => [$key => $settings[$key]])
            ->all();
    }

    private function defaultPaymentBaseUrl(?string $provider, ?string $environment = null): string
    {
        return match ($provider) {
            'asaas' => ($environment === 'sandbox')
                ? (string) config('services.asaas.sandbox_base_url', 'https://api-sandbox.asaas.com/v3')
                : (string) config('services.asaas.base_url', 'https://api.asaas.com/v3'),
            'pagbank' => ($environment === 'sandbox')
                ? (string) config('services.pagbank.sandbox_base_url', 'https://sandbox.api.pagseguro.com')
                : (string) config('services.pagbank.base_url', 'https://api.pagseguro.com'),
            default => (string) config('services.abacatepay.base_url', 'https://api.abacatepay.com/v2'),
        };
    }

    private function paymentConnectionSettingsChanged(
        ?string $provider,
        array $settings,
        array $existingSettings,
        ?string $existingProvider
    ): bool {
        if (($provider ?? null) !== ($existingProvider ?? null)) {
            return true;
        }

        foreach (['api_key', 'webhook_secret', 'base_url'] as $key) {
            if (($settings[$key] ?? null) !== ($existingSettings[$key] ?? null)) {
                return true;
            }
        }

        if (($provider ?? null) === 'pagbank' || ($existingProvider ?? null) === 'pagbank') {
            if (($settings['environment'] ?? null) !== ($existingSettings['environment'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private function pagBankConnectServiceConfigured(Department $department): bool
    {
        return $this->pagBankConnectService->isConfigured($department);
    }

    private function hasScopedDepartmentEditorAccess(Request $request, Department $department, int $organizationId): bool
    {
        $user = $request->user();

        if (! $user || $user->hasGlobalManagementAccess()) {
            return false;
        }

        return in_array($department->id, $user->managedDepartmentIds($organizationId), true);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function scopedDepartmentEditableAttributes(array $validated): array
    {
        return [
            'description' => $validated['description'] ?? null,
            'initial_message' => $validated['initial_message'] ?? null,
            'is_public_entry' => $validated['is_public_entry'] ?? false,
            'is_internal_entry' => $validated['is_internal_entry'] ?? false,
            'is_ticket_department' => $validated['is_ticket_department'] ?? false,
            'custom_message_variables' => $validated['custom_message_variables'] ?? null,
            'sla_department_first_response_minutes' => $validated['sla_department_first_response_minutes'] ?? null,
            'sla_attendant_first_response_minutes' => $validated['sla_attendant_first_response_minutes'] ?? null,
            'sla_notify_responsible_after_minutes' => $validated['sla_notify_responsible_after_minutes'] ?? null,
            'sla_notify_attendant_after_minutes' => $validated['sla_notify_attendant_after_minutes'] ?? null,
        ];
    }

    /**
     * @return Collection<int, Department>
     */
    private function parentOptions(int $organizationId, ?int $excludingDepartmentId = null)
    {
        return Department::query()
            ->where('organization_id', $organizationId)
            ->when($excludingDepartmentId, fn ($query) => $query->where('id', '!=', $excludingDepartmentId))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    private function weekDays(): array
    {
        return [
            1 => 'Segunda-feira',
            2 => 'Terca-feira',
            3 => 'Quarta-feira',
            4 => 'Quinta-feira',
            5 => 'Sexta-feira',
            6 => 'Sabado',
            0 => 'Domingo',
        ];
    }

    /**
     * @return array<int, array{is_closed:bool,intervals:array<int, array{opens_at:?string,closes_at:?string}>}>
     */
    private function defaultBusinessHours(): array
    {
        return collect($this->weekDays())->mapWithKeys(function ($label, $day) {
            $isWeekend = in_array($day, [0, 6], true);

            return [$day => [
                'is_closed' => $isWeekend,
                'intervals' => $isWeekend ? [] : [[
                    'opens_at' => '08:00',
                    'closes_at' => '18:00',
                ]],
            ]];
        })->all();
    }

    /**
     * @return array<int, array{is_closed:bool,intervals:array<int, array{opens_at:?string,closes_at:?string}>}>
     */
    private function existingBusinessHours(Department $department): array
    {
        $defaults = $this->defaultBusinessHours();

        foreach ($department->businessHours->groupBy('day_of_week') as $day => $hoursByDay) {
            $isClosed = $hoursByDay->every(fn ($hours) => (bool) $hours->is_closed);
            $intervals = $hoursByDay
                ->reject(fn ($hours) => $hours->is_closed || ! $hours->opens_at || ! $hours->closes_at)
                ->sortBy('interval_order')
                ->map(fn ($hours) => [
                    'opens_at' => $hours->opens_at?->format('H:i'),
                    'closes_at' => $hours->closes_at?->format('H:i'),
                ])
                ->values()
                ->all();

            $defaults[(int) $day] = [
                'is_closed' => $isClosed && empty($intervals),
                'intervals' => $intervals,
            ];
        }

        return $defaults;
    }

    private function syncBusinessHours(Department $department, Request $request, int $organizationId): void
    {
        $payload = $request->input('business_hours', []);

        foreach (array_keys($this->weekDays()) as $dayOfWeek) {
            $row = $payload[$dayOfWeek] ?? [];
            $isClosed = filter_var($row['is_closed'] ?? false, FILTER_VALIDATE_BOOL);
            $intervals = collect($row['intervals'] ?? [])
                ->map(fn ($interval) => [
                    'opens_at' => ($interval['opens_at'] ?? null) ?: null,
                    'closes_at' => ($interval['closes_at'] ?? null) ?: null,
                ])
                ->filter(fn ($interval) => $interval['opens_at'] && $interval['closes_at'])
                ->values();

            DepartmentBusinessHour::query()
                ->where('department_id', $department->id)
                ->where('day_of_week', $dayOfWeek)
                ->delete();

            if ($isClosed || $intervals->isEmpty()) {
                DepartmentBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'department_id' => $department->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => 1,
                    'opens_at' => null,
                    'closes_at' => null,
                    'is_closed' => true,
                ]);

                continue;
            }

            foreach ($intervals as $index => $interval) {
                DepartmentBusinessHour::query()->create([
                    'organization_id' => $organizationId,
                    'department_id' => $department->id,
                    'day_of_week' => $dayOfWeek,
                    'interval_order' => $index + 1,
                    'opens_at' => $interval['opens_at'],
                    'closes_at' => $interval['closes_at'],
                    'is_closed' => false,
                ]);
            }
        }
    }

    private function syncPaymentProducts(Department $department, Request $request, int $organizationId): void
    {
        $products = collect($request->input('payment_products', []))
            ->map(function ($product) {
                return [
                    'name' => trim((string) ($product['name'] ?? '')),
                    'description' => filled($product['description'] ?? null) ? trim((string) $product['description']) : null,
                    'amount' => BrazilianMoney::parseToCents($product['amount'] ?? null),
                    'requires_student_context' => filter_var($product['requires_student_context'] ?? false, FILTER_VALIDATE_BOOL),
                    'is_active' => filter_var($product['is_active'] ?? true, FILTER_VALIDATE_BOOL),
                    'sort_order' => (int) ($product['sort_order'] ?? 0),
                ];
            })
            ->filter(fn (array $product) => $product['name'] !== '' && $product['amount'] > 0)
            ->values();

        DepartmentPaymentProduct::query()
            ->where('department_id', $department->id)
            ->delete();

        foreach ($products as $product) {
            DepartmentPaymentProduct::query()->create([
                'organization_id' => $organizationId,
                'department_id' => $department->id,
                'name' => $product['name'],
                'description' => $product['description'],
                'amount' => $product['amount'],
                'requires_student_context' => $product['requires_student_context'],
                'is_active' => $product['is_active'],
                'sort_order' => $product['sort_order'],
            ]);
        }
    }
}
