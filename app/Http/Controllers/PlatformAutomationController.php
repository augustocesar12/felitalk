<?php

namespace App\Http\Controllers;

use App\Models\AutomationWebhook;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\PlatformAlert;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Services\Automation\AutomationTemplateCatalog;
use App\Services\Automation\ServiceSchedulingTemplateRenderer;
use App\Services\Features\EntitlementService;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Messaging\AutomationOperationsService;
use App\Services\Messaging\EventCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PlatformAutomationController extends Controller
{
    private const PERMISSIONS = ['read', 'messages:send', 'crm:write', 'digital:write'];

    public function index(AutomationEndpointPolicy $policy, Request $request, AutomationTemplateCatalog $catalog)
    {
        $recentDeliveries = EventDelivery::where('created_at', '>=', now()->subDay());
        $delivered = (clone $recentDeliveries)->where('status', 'delivered')->count();
        $finished = $delivered + (clone $recentDeliveries)->where('status', 'failed')->count();

        $niche = $request->query('niche');
        $niche = is_string($niche) && in_array($niche, ['barbearia', 'salao', 'manicure', 'contabilidade', 'escola', 'servicos'], true) ? $niche : null;

        return view('platform.automations', [
            'automationProfiles' => $catalog->profiles($niche),
            'automationNiche' => $niche,
            'templateOrganizations' => Organization::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'databaseHosts' => PlatformSetting::where('key', 'automation_webhook_hosts')->value('value') ?? [],
            'environmentHosts' => config('event_engine.webhook_hosts', []),
            'effectiveHosts' => $policy->allowedHosts(),
            'operations' => [
                'production_receivers' => AutomationWebhook::where('is_active', true)->where('environment', 'production')->where('release_status', 'production')->count(),
                'success_rate' => $finished > 0 ? round($delivered * 100 / $finished, 1) : null,
                'open_alerts' => PlatformAlert::whereNull('resolved_at')->count(),
                'event_worker' => PlatformSetting::where('key', 'event_worker_heartbeat')->value('value')['at'] ?? null,
                'automation_worker' => PlatformSetting::where('key', 'automation_worker_heartbeat')->value('value')['at'] ?? null,
            ],
        ]);
    }

    public function exportSchedulingTemplate(Request $request, ServiceSchedulingTemplateRenderer $renderer, EntitlementService $entitlements)
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'client_id' => ['required', 'string', 'max:190'],
        ]);
        $organization = Organization::query()->findOrFail($data['organization_id']);
        abort_unless($organization->is_active && $organization->isCommerciallyAuthorized(), 403);
        foreach (['attendance', 'automation', 'scheduling.enabled'] as $feature) {
            abort_unless($entitlements->allows($organization, $feature), 403, 'A organização não possui os recursos exigidos pelo template.');
        }
        $application = IntegrationApplication::query()->where('organization_id', $organization->id)
            ->where('client_id', $data['client_id'])->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->firstOrFail();
        abort_unless(in_array('read', $application->permissions ?? [], true), 422, 'A aplicação precisa de permissão de leitura.');
        $workflow = $renderer->render($organization->id, (string) ($organization->timezone ?: config('app.timezone')),
            $application->client_id, (string) config('app.url'));
        $content = json_encode($workflow, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->audit($request, $organization, 'automation.template_exported', [
            'application_id' => $application->id, 'profile' => 'service_scheduling',
            'version' => ServiceSchedulingTemplateRenderer::VERSION, 'checksum' => hash('sha256', $content),
            'status' => 'homologation',
        ]);

        return response($content, 200, [
            'Content-Type' => 'application/json',
            'Content-Disposition' => 'attachment; filename="felitalk-services-'.$organization->id.'-homologation.json"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function updateSharedGuided(Request $request)
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'client_id' => ['nullable', 'string', 'max:190'],
            'mode' => ['required', Rule::in(['disabled', 'shadow', 'operational'])],
        ]);
        $organization = Organization::query()->findOrFail($data['organization_id']);
        $application = null;
        if ($data['mode'] !== 'disabled') {
            $application = IntegrationApplication::query()->where('organization_id', $organization->id)
                ->where('client_id', $data['client_id'] ?? '')->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->firstOrFail();
            abort_unless(in_array('messages:send', $application->permissions ?? [], true), 422);
        }
        if ($data['mode'] === 'operational') {
            $url = (string) config('event_engine.shared_guided_webhook_url');
            abort_unless($url !== '' && app(AutomationEndpointPolicy::class)->accepts($url)
                && $organization->automationWebhooks()->where('webhook_url', $url)->where('event_name', 'message.received')
                    ->where('is_active', true)->where('environment', 'production')->where('release_status', 'production')
                    ->where('last_test_status', 'success')->exists(), 422, 'Homologue e publique o receptor compartilhado primeiro.');
        }
        $settings = $organization->settings ?? [];
        $settings['shared_guided_scheduling'] = ['application_id' => $application?->id, 'mode' => $data['mode']];
        $organization->update(['settings' => $settings]);
        $this->audit($request, $organization, 'automation.shared_guided_updated', $settings['shared_guided_scheduling']);

        return back()->with('success', 'Vínculo de automação compartilhada atualizado. O motor atual não foi alterado.');
    }

    public function guide()
    {
        return view('platform.automation-guide', [
            'applicationUrl' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    public function deliveries(Request $request)
    {
        $status = in_array($request->query('status'), ['pending', 'delivered', 'failed', 'cancelled'], true) ? $request->query('status') : null;
        $deliveries = EventDelivery::with(['event:id,event_id,organization_id,type,created_at', 'webhook:id,name,webhook_url'])
            ->when($status, fn ($query) => $query->where('status', $status))->latest('id')->paginate(30)->withQueryString();
        $alerts = PlatformAlert::with('organization:id,name')->whereNull('resolved_at')->latest()->limit(20)->get();

        return view('platform.automation-deliveries', compact('deliveries', 'alerts', 'status'));
    }

    public function updateHosts(Request $request)
    {
        $data = $request->validate(['hosts' => ['nullable', 'string', 'max:4000']]);
        $hosts = collect(preg_split('/[\r\n,]+/', (string) ($data['hosts'] ?? '')))
            ->map(fn ($host) => strtolower(trim($host)))->filter()->unique()->values();
        foreach ($hosts as $host) {
            if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw ValidationException::withMessages(['hosts' => "Host inválido: {$host}. Informe apenas o domínio, sem https:// ou caminho."]);
            }
        }
        $proposedHosts = collect(config('event_engine.webhook_hosts', []))->merge($hosts)->map(fn ($host) => strtolower(trim((string) $host)))->unique();
        $affectedClients = AutomationWebhook::with('organization')->where('is_active', true)->whereIn('event_name', ['message.received', '*'])->get()
            ->filter(fn ($hook) => ($hook->organization?->settings['automation_engine'] ?? 'internal') === 'external'
                && ! $proposedHosts->contains(strtolower((string) parse_url($hook->webhook_url, PHP_URL_HOST))))
            ->pluck('organization.name')->unique()->values();
        if ($affectedClients->isNotEmpty()) {
            throw ValidationException::withMessages(['hosts' => 'A alteração interromperia o fluxo externo de: '.$affectedClients->join(', ').'. Mude esses clientes para o fluxo interno ou autorize os hosts usados.']);
        }
        PlatformSetting::updateOrCreate(['key' => 'automation_webhook_hosts'], ['value' => $hosts->all()]);
        $this->audit($request, null, 'automation.hosts_updated', ['hosts' => $hosts->all()]);

        return back()->with('success', 'Hosts de automação atualizados.');
    }

    public function updateEngine(Request $request, Organization $organization, AutomationEndpointPolicy $policy)
    {
        $data = $request->validate([
            'engine' => ['required', Rule::in(['internal', 'external'])],
            'automation_enabled' => ['nullable', 'boolean'],
        ]);
        $settings = $organization->settings ?? [];
        $automationEnabled = array_key_exists('automation_enabled', $data)
            ? $request->boolean('automation_enabled')
            : $organization->hasFeature('automation_advanced');

        if ($data['engine'] === 'external') {
            if (! $automationEnabled) {
                throw ValidationException::withMessages(['engine' => 'Habilite as automações avançadas para este cliente antes de selecionar o fluxo externo.']);
            }
            $hasReceiver = $organization->automationWebhooks()->where('is_active', true)->whereIn('event_name', ['message.received', '*'])->get()
                ->contains(fn ($hook) => $hook->environment === 'production' && $hook->release_status === 'production' && $policy->accepts($hook->webhook_url));
            if (! $hasReceiver) {
                throw ValidationException::withMessages(['engine' => 'Cadastre e ative um receptor autorizado de message.received antes de usar o fluxo externo.']);
            }
        }

        if (array_key_exists('automation_enabled', $data) && ! $organization->license()->exists()) {
            $settings['feature_overrides'] = array_merge($settings['feature_overrides'] ?? [], ['automation_advanced' => $automationEnabled]);
        }
        $settings['automation_engine'] = $automationEnabled ? $data['engine'] : 'internal';
        $organization->update(['settings' => $settings]);
        $this->audit($request, $organization, 'automation.engine_updated', [
            'engine' => $settings['automation_engine'],
            'automation_enabled' => $automationEnabled,
        ]);

        return back()->with('success', 'Fluxo de automação do cliente atualizado.');
    }

    public function storeWebhook(Request $request, Organization $organization, AutomationEndpointPolicy $policy)
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'event_name' => ['required', Rule::in(EventCatalog::all())],
            'environment' => ['nullable', Rule::in(['testing', 'production'])],
            'release_status' => ['nullable', Rule::in(['draft', 'homologation', 'production'])],
            'workflow_version' => ['nullable', 'string', 'max:50'],
            'webhook_url' => ['required', 'url:https', 'max:2048'],
            'secret' => ['required', 'string', 'min:32', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        if (! $policy->accepts($data['webhook_url'])) {
            throw ValidationException::withMessages(['webhook_url' => 'Use HTTPS e um host previamente autorizado em Automações.']);
        }
        if (($data['release_status'] ?? 'draft') === 'production') {
            throw ValidationException::withMessages(['release_status' => 'Crie o receptor como rascunho ou homologação, execute o teste e publique depois.']);
        }
        $hook = $organization->automationWebhooks()->create([...$data, 'name' => ($data['name'] ?? null) ?: 'Workflow '.$data['event_name'],
            'environment' => $data['environment'] ?? 'testing', 'release_status' => $data['release_status'] ?? 'draft',
            'is_active' => $request->boolean('is_active')]);
        $this->audit($request, $organization, 'automation.webhook_created', ['webhook_id' => $hook->id, 'event' => $hook->event_name, 'host' => parse_url($hook->webhook_url, PHP_URL_HOST)]);

        return back()->with('success', 'Receptor n8n cadastrado.');
    }

    public function updateWebhook(Request $request, Organization $organization, AutomationWebhook $webhook, AutomationEndpointPolicy $policy)
    {
        abort_unless($webhook->organization_id === $organization->id, 404);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:100'],
            'event_name' => ['required', Rule::in(EventCatalog::all())],
            'environment' => ['nullable', Rule::in(['testing', 'production'])],
            'release_status' => ['nullable', Rule::in(['draft', 'homologation', 'production'])],
            'workflow_version' => ['nullable', 'string', 'max:50'],
            'webhook_url' => ['required', 'url:https', 'max:2048'],
            'secret' => ['nullable', 'string', 'min:32', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        if (! $policy->accepts($data['webhook_url'])) {
            throw ValidationException::withMessages(['webhook_url' => 'Use HTTPS e um host previamente autorizado em Automações.']);
        }
        $connectionChanged = $data['webhook_url'] !== $webhook->webhook_url || filled($data['secret'] ?? null);
        if ($connectionChanged && ($data['release_status'] ?? $webhook->release_status) === 'production') {
            throw ValidationException::withMessages(['release_status' => 'URL ou segredo mudou. Selecione homologação, salve, teste e publique novamente.']);
        }
        if (($data['release_status'] ?? $webhook->release_status) === 'production'
            && $webhook->release_status !== 'production' && $webhook->last_test_status !== 'success') {
            throw ValidationException::withMessages(['release_status' => 'Execute um teste bem-sucedido antes de publicar o receptor em produção.']);
        }
        if (blank($data['secret'] ?? null)) {
            unset($data['secret']);
        }
        $data['is_active'] = $request->boolean('is_active');
        if ($connectionChanged) {
            $data['last_tested_at'] = null;
            $data['last_test_status'] = null;
        }
        $webhook->update($data);
        $this->restoreInternalFlowWithoutReceiver($organization);
        $this->audit($request, $organization, 'automation.webhook_updated', ['webhook_id' => $webhook->id,
            'event' => $webhook->event_name, 'active' => $webhook->is_active, 'environment' => $webhook->environment,
            'release_status' => $webhook->release_status, 'workflow_version' => $webhook->workflow_version]);

        return back()->with('success', 'Receptor n8n atualizado.');
    }

    public function testWebhook(Request $request, Organization $organization, AutomationWebhook $webhook, AutomationOperationsService $operations)
    {
        abort_unless($webhook->organization_id === $organization->id, 404);
        $result = $operations->test($webhook);
        $this->audit($request, $organization, 'automation.webhook_tested', ['webhook_id' => $webhook->id, ...$result]);

        return back()->with($result['success'] ? 'success' : 'automation_test_error', $result['success']
            ? "Teste concluído com HTTP {$result['http_status']} em {$result['response_ms']} ms."
            : 'Teste falhou: '.($result['reason'] ?? 'erro desconhecido').($result['http_status'] ? " (HTTP {$result['http_status']})" : '').'.');
    }

    public function updateConfiguration(Request $request, Organization $organization)
    {
        $data = $request->validate([
            'request_timeout_seconds' => ['required', 'integer', 'min:5', 'max:60'],
            'failure_threshold' => ['required', 'integer', 'min:1', 'max:20'],
            'fallback_action' => ['required', Rule::in(['internal', 'disable_receiver', 'human_handoff', 'alert_only'])],
            'default_department_id' => ['nullable', 'integer'],
            'operation_mode' => ['required', Rule::in(['assisted', 'automatic'])],
            'human_handoff_after' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        if (! empty($data['default_department_id'])) {
            abort_unless($organization->departments()->whereKey($data['default_department_id'])->exists(), 422);
        }
        $settings = $organization->settings ?? [];
        $settings['automation_configuration'] = $data;
        $organization->update(['settings' => $settings]);
        $this->audit($request, $organization, 'automation.configuration_updated', $data);

        return back()->with('success', 'Parâmetros operacionais atualizados.');
    }

    public function retryDelivery(Request $request, EventDelivery $delivery)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'min:5', 'max:500']]);
        $reason = trim((string) ($data['reason'] ?? '')) ?: 'Reenvio manual sem justificativa informada.';
        abort_unless(in_array($delivery->status, ['failed', 'cancelled'], true), 422, 'Somente entregas encerradas podem ser reenviadas.');
        $delivery->update(['status' => 'pending', 'attempts' => 0, 'available_at' => null, 'http_status' => null,
            'failure_reason' => null, 'resolved_at' => null, 'retried_by' => $request->user()->id,
            'replayed_at' => now(), 'replay_reason' => $reason]);
        $this->audit($request, $delivery->event?->organization, 'automation.delivery_retried', [
            'delivery_id' => $delivery->id, 'event_id' => $delivery->event?->event_id,
            'reason' => $reason, 'original_event' => $delivery->event?->event_id,
        ]);

        return back()->with('success', 'Entrega colocada novamente na fila. O n8n deve deduplicar pelo event_id.');
    }

    public function cancelDelivery(Request $request, EventDelivery $delivery)
    {
        abort_unless(in_array($delivery->status, ['pending', 'failed'], true), 422);
        $delivery->update(['status' => 'cancelled', 'resolved_at' => now()]);
        $this->audit($request, $delivery->event?->organization, 'automation.delivery_cancelled', ['delivery_id' => $delivery->id]);

        return back()->with('success', 'Entrega cancelada.');
    }

    public function resolveAlert(Request $request, PlatformAlert $alert)
    {
        $alert->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);
        $this->audit($request, $alert->organization, 'automation.alert_resolved', ['alert_id' => $alert->id]);

        return back()->with('success', 'Alerta marcado como resolvido.');
    }

    public function destroyWebhook(Request $request, Organization $organization, AutomationWebhook $webhook)
    {
        abort_unless($webhook->organization_id === $organization->id, 404);
        $id = $webhook->id;
        $webhook->delete();
        $this->restoreInternalFlowWithoutReceiver($organization);
        $this->audit($request, $organization, 'automation.webhook_deleted', ['webhook_id' => $id]);

        return back()->with('success', 'Receptor removido; o fluxo interno foi restaurado quando necessário.');
    }

    public function storeApplication(Request $request, Organization $organization)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'origin' => ['required', 'url:https', 'max:255'],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => [Rule::in(self::PERMISSIONS)],
            'allowed_ips' => ['nullable', 'string', 'max:2000'],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);
        $origin = rtrim($data['origin'], '/');
        if ((parse_url($origin, PHP_URL_PATH) ?? '') !== '' || parse_url($origin, PHP_URL_QUERY) || parse_url($origin, PHP_URL_FRAGMENT)) {
            throw ValidationException::withMessages(['origin' => 'Informe somente a origem HTTPS, sem caminho, consulta ou fragmento.']);
        }
        $secret = Str::random(64);
        $application = IntegrationApplication::create([
            'organization_id' => $organization->id, 'name' => $data['name'], 'client_id' => (string) Str::uuid(),
            'secret_hash' => hash('sha256', $secret), 'allowed_origins' => [$origin],
            'permissions' => array_values(array_unique($data['permissions'] ?? [])),
            'allowed_ips' => $this->validatedIps($data['allowed_ips'] ?? ''), 'expires_at' => $data['expires_at'] ?? null,
            'secret_rotated_at' => now(), 'is_active' => true,
        ]);
        $this->audit($request, $organization, 'automation.application_created', ['application_id' => $application->id, 'permissions' => $application->permissions]);

        return back()->with('success', 'Credencial criada. Copie o segredo agora; ele não será exibido novamente.')
            ->with('integration_credentials', ['client_id' => $application->client_id, 'secret' => $secret]);
    }

    public function updateApplication(Request $request, Organization $organization, IntegrationApplication $application)
    {
        abort_unless($application->organization_id === $organization->id, 404);
        $data = $request->validate([
            'permissions' => ['nullable', 'array'], 'permissions.*' => [Rule::in(self::PERMISSIONS)],
            'is_active' => ['nullable', 'boolean'], 'rotate_secret' => ['nullable', 'boolean'],
            'allowed_ips' => ['nullable', 'string', 'max:2000'], 'expires_at' => ['nullable', 'date', 'after:today'],
        ]);
        $update = ['permissions' => array_values(array_unique($data['permissions'] ?? [])), 'is_active' => $request->boolean('is_active'),
            'allowed_ips' => $this->validatedIps($data['allowed_ips'] ?? ''), 'expires_at' => $data['expires_at'] ?? null];
        $secret = null;
        if ($request->boolean('rotate_secret')) {
            $secret = Str::random(64);
            $update['secret_hash'] = hash('sha256', $secret);
            $update['secret_rotated_at'] = now();
        }
        $application->update($update);
        $this->audit($request, $organization, 'automation.application_updated', ['application_id' => $application->id, 'permissions' => $application->permissions, 'active' => $application->is_active, 'secret_rotated' => $secret !== null]);
        $response = back()->with('success', $secret ? 'Credencial atualizada. Copie o novo segredo agora.' : 'Credencial atualizada.');

        return $secret ? $response->with('integration_credentials', ['client_id' => $application->client_id, 'secret' => $secret]) : $response;
    }

    private function audit(Request $request, ?Organization $organization, string $action, array $metadata): void
    {
        PlatformAuditLog::create(['actor_id' => $request->user()->id, 'organization_id' => $organization?->id,
            'action' => $action, 'route' => $request->route()?->getName(), 'ip_address' => $request->ip(), 'metadata' => $metadata]);
    }

    private function restoreInternalFlowWithoutReceiver(Organization $organization): void
    {
        $settings = $organization->settings ?? [];
        if (($settings['automation_engine'] ?? 'internal') === 'external'
            && ! $organization->automationWebhooks()->where('is_active', true)->where('environment', 'production')
                ->where('release_status', 'production')->whereIn('event_name', ['message.received', '*'])->exists()) {
            $settings['automation_engine'] = 'internal';
            $organization->update(['settings' => $settings]);
        }
    }

    private function validatedIps(string $input): array
    {
        $ips = collect(preg_split('/[\s,]+/', trim($input)))->filter()->unique()->values();
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP)) {
                throw ValidationException::withMessages(['allowed_ips' => "IP inválido: {$ip}."]);
            }
        }

        return $ips->all();
    }
}
