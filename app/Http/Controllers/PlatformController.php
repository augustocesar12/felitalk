<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\PlatformAccessSession;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Platform\TenantDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PlatformController extends Controller
{
    public function dashboard(Request $request)
    {
        $days = in_array($request->integer('days'), [7, 30, 90], true) ? $request->integer('days') : 7;
        $since = now()->subDays($days);
        $accountSearch = mb_substr(trim((string) $request->query('account_search', '')), 0, 150);
        $accounts = User::query()
            ->select(['id', 'organization_id', 'name', 'email', 'role', 'is_active', 'is_platform_admin'])
            ->with('organization:id,name')
            ->when($accountSearch !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', '%'.$accountSearch.'%')
                ->orWhere('email', 'like', '%'.$accountSearch.'%')))
            ->orderBy('name')->orderBy('id')->paginate(15, ['*'], 'accounts_page')->withQueryString();
        $metrics = [
            'organizations' => Organization::count(), 'active_organizations' => Organization::where('is_active', true)->count(),
            'users' => User::where('is_active', true)->where('is_platform_admin', false)->count(),
            'connected' => WhatsappInstance::where('is_active', true)->where('status', 'connected')->count(),
            'instances' => WhatsappInstance::where('is_active', true)->count(),
            'waiting' => Conversation::where('status', 'waiting')->count(),
            'open' => Conversation::where('status', 'open')->count(),
            'messages' => ConversationMessage::where('created_at', '>=', $since)->count(),
            'failed_messages' => ConversationMessage::where('created_at', '>=', $since)->where('status', 'failed')->count(),
            'pending_events' => DomainEvent::where('status', 'pending')->count(),
            'failed_events' => DomainEvent::whereIn('status', ['failed', 'processing'])->count(),
            'failed_deliveries' => EventDelivery::where('status', 'failed')->count(),
            'queue_jobs' => DB::table('jobs')->count(),
            'last_event' => DomainEvent::where('status', 'completed')->max('updated_at'),
        ];
        $topOrganizations = Organization::withCount(['conversationMessages as period_messages_count' => fn ($q) => $q->where('created_at', '>=', $since)])
            ->orderByDesc('period_messages_count')->limit(8)->get();
        $failures = DomainEvent::whereIn('status', ['failed', 'processing'])->latest()->limit(10)->get(['id', 'organization_id', 'type', 'status', 'updated_at']);
        $start = microtime(true);
        DB::select('select 1');
        $system = ['database_ms' => round((microtime(true) - $start) * 1000, 1),
            'free_disk_gb' => round((disk_free_space(base_path()) ?: 0) / 1024 ** 3, 1),
            'php_memory_mb' => round(memory_get_usage(true) / 1024 ** 2, 1), 'php' => PHP_VERSION];

        return view('platform.dashboard', compact('days', 'metrics', 'topOrganizations', 'failures', 'system', 'accounts', 'accountSearch'));
    }

    public function organizations(Request $request)
    {
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 150);
        $organizations = Organization::when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
            ->withCount(['users', 'conversations', 'whatsappInstances'])->latest()->paginate(20)->withQueryString();

        return view('platform.organizations', compact('organizations', 'search'));
    }

    public function organization(Organization $organization, AutomationEndpointPolicy $endpointPolicy)
    {
        $users = $organization->users()->where('is_platform_admin', false)->orderBy('name')->paginate(20);
        $instances = $organization->whatsappInstances()->get(['id', 'name', 'provider', 'status', 'is_active']);
        $license = OrganizationLicense::where('organization_id', $organization->id)->first();
        $counts = ['messages' => $organization->conversationMessages()->count(),
            'waiting' => $organization->conversations()->where('status', 'waiting')->count(),
            'open' => $organization->conversations()->where('status', 'open')->count()];
        $webhooks = $organization->automationWebhooks()->withCount([
            'deliveries as delivered_count' => fn ($q) => $q->where('status', 'delivered'),
            'deliveries as failed_count' => fn ($q) => $q->where('status', 'failed'),
        ])->orderBy('event_name')->get();
        $applications = IntegrationApplication::where('organization_id', $organization->id)->orderBy('name')->get();
        $incomingWebhooks = $webhooks->whereIn('event_name', ['message.received', '*'])->where('is_active', true)
            ->where('environment', 'production')->where('release_status', 'production');
        $automationReadiness = [
            'module' => $organization->hasFeature('automation_advanced'),
            'receiver' => $incomingWebhooks->isNotEmpty(),
            'authorized_receiver' => $incomingWebhooks->contains(fn ($hook) => $endpointPolicy->accepts($hook->webhook_url)),
            'credential' => $applications->contains(fn ($application) => $application->is_active),
            'external' => ($organization->settings['automation_engine'] ?? 'internal') === 'external',
        ];

        return view('platform.organization', compact('organization', 'users', 'instances', 'license', 'counts', 'webhooks', 'applications', 'automationReadiness'));
    }

    public function startView(Request $request, Organization $organization)
    {
        $request->merge(['access_mode' => $request->input('access_mode', 'view')]);
        $passwordRules = $request->input('access_mode') === 'configure'
            ? ['required', 'current_password']
            : ['nullable'];
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'access_mode' => ['required', Rule::in(['view', 'configure'])],
            'current_password' => $passwordRules,
        ]);
        abort_if($request->session()->has('platform_view_id'), 409, 'Encerre a visualizacao atual antes de iniciar outra.');
        abort_unless($organization->is_active, 403, 'Empresa inativa.');
        $target = $organization->users()->where('is_active', true)->where('is_platform_admin', false)->findOrFail($data['user_id']);
        abort_if($data['access_mode'] === 'configure' && ! $target->isAdmin(), 403, 'A configuração assistida exige um administrador ativo do cliente.');
        $access = DB::transaction(function () use ($request, $organization, $target, $data) {
            $access = PlatformAccessSession::create(['id' => (string) Str::uuid(), 'actor_id' => $request->user()->id,
                'target_user_id' => $target->id, 'organization_id' => $organization->id,
                'access_mode' => $data['access_mode'], 'reason' => $data['reason'], 'ip_address' => $request->ip(),
                'expires_at' => now()->addMinutes($data['access_mode'] === 'configure' ? 15 : 30)]);
            PlatformAuditLog::create(['actor_id' => $request->user()->id, 'target_user_id' => $target->id,
                'organization_id' => $organization->id, 'access_session_id' => $access->id,
                'action' => $data['access_mode'] === 'configure' ? 'support.started' : 'view.started',
                'ip_address' => $request->ip(), 'metadata' => ['reason' => $data['reason'], 'access_mode' => $data['access_mode']]]);

            return $access;
        });
        $request->session()->regenerate();
        $request->session()->put('platform_view_id', $access->id);

        return redirect()->route($data['access_mode'] === 'configure' ? 'settings.organization.edit' : 'conversations.index');
    }

    public function stopView(Request $request)
    {
        $access = PlatformAccessSession::where('actor_id', $request->user()->id)->find($request->session()->get('platform_view_id'));
        if ($access && ! $access->ended_at) {
            $access->update(['ended_at' => now(), 'end_reason' => 'operator_return']);
            PlatformAuditLog::create(['actor_id' => $request->user()->id, 'target_user_id' => $access->target_user_id,
                'organization_id' => $access->organization_id, 'access_session_id' => $access->id,
                'action' => $access->access_mode === 'configure' ? 'support.ended' : 'view.ended', 'ip_address' => $request->ip()]);
        }
        $request->session()->forget('platform_view_id');
        $request->session()->regenerate();

        return redirect()->route('platform.dashboard')->with('success', 'Visualizacao encerrada. Voce voltou a plataforma.');
    }

    public function audit()
    {
        $logs = PlatformAuditLog::with(['actor:id,name', 'target:id,name', 'organization:id,name'])->latest('id')->paginate(30);

        return view('platform.audit', compact('logs'));
    }

    public function destroyOrganization(Request $request, Organization $organization, TenantDeletionService $deletion): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'organization_name' => ['required', 'string', Rule::in([$organization->name])],
            'acknowledge_remote_resources' => ['accepted'],
        ], [
            'organization_name.in' => 'Digite exatamente o nome da empresa para confirmar.',
            'acknowledge_remote_resources.accepted' => 'Confirme que recursos externos serão revisados separadamente.',
        ]);

        try {
            $deletion->delete($organization, $request->user(), (string) $request->ip());
        } catch (\RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('platform.organizations')->with('success', 'Tenant excluído definitivamente. A operação foi registrada na auditoria.');
    }
}
