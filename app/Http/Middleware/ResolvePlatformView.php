<?php

namespace App\Http\Middleware;

use App\Models\PlatformAccessSession;
use App\Models\PlatformAuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ResolvePlatformView
{
    public function handle(Request $request, Closure $next)
    {
        $sessionId = $request->session()->get('platform_view_id');
        if (! $sessionId || $request->routeIs('platform.*')) {
            return $next($request);
        }
        $actor = Auth::guard('web')->user()?->fresh();
        $access = PlatformAccessSession::with('target.organization')->find($sessionId);
        if ($request->routeIs('logout')) {
            if ($access && $access->actor_id === $actor?->id && ! $access->ended_at) {
                $access->update(['ended_at' => now(), 'end_reason' => 'logout']);
            }
            $request->session()->forget('platform_view_id');

            return $next($request);
        }
        $target = $access?->target;
        if (! $actor?->isSuperAdmin() || ! $access || $access->actor_id !== $actor->id || $access->ended_at
            || $access->expires_at->isPast() || ! $target?->is_active || $target->isSuperAdmin()
            || ! $target->organization?->is_active || $target->organization_id !== $access->organization_id) {
            $request->session()->forget('platform_view_id');
            if ($access && ! $access->ended_at) {
                $access->update(['ended_at' => now(), 'end_reason' => 'expired_or_revoked']);
            }
            abort(403, 'A visualizacao expirou ou foi revogada. Retorne ao painel da plataforma.');
        }
        $accessMode = $access->access_mode ?: 'view';
        $readOnlyAllowed = $request->isMethod('GET') && $request->routeIs(
            'conversations.index', 'conversations.refresh', 'conversations.show', 'conversations.messages.latest',
            'crm.index', 'reports.index', 'settings.contacts.index', 'notifications.index', 'notifications.poll', 'help.index'
        );
        $attemptsCredentialChange = $request->routeIs('settings.attendants.update')
            && filled($request->input('password'));
        $configurationAllowed = $accessMode === 'configure' && ! $attemptsCredentialChange && $request->routeIs(
            'settings.organization.edit', 'settings.organization.update',
            'settings.departments.index', 'settings.departments.create', 'settings.departments.store',
            'settings.departments.edit', 'settings.departments.update',
            'settings.attendants.index', 'settings.attendants.edit', 'settings.attendants.update',
            'settings.staff-members.index', 'settings.staff-members.create', 'settings.staff-members.store',
            'settings.staff-members.edit', 'settings.staff-members.update',
            'settings.message-templates.index', 'settings.message-templates.create', 'settings.message-templates.store',
            'settings.message-templates.edit', 'settings.message-templates.update',
            'settings.whatsapp-instances.index', 'settings.whatsapp-instances.create', 'settings.whatsapp-instances.store',
            'settings.whatsapp-instances.edit', 'settings.whatsapp-instances.update',
            'settings.whatsapp-instances.destroy',
            'onboarding.whatsapp.connect', 'onboarding.whatsapp.status',
            'help.index'
        );
        $allowed = $accessMode === 'configure' ? $configurationAllowed : $readOnlyAllowed;
        $actionPrefix = $accessMode === 'configure' ? 'support' : 'view';
        $audit = PlatformAuditLog::create(['actor_id' => $actor->id, 'target_user_id' => $target->id,
            'organization_id' => $access->organization_id, 'access_session_id' => $access->id,
            'action' => $allowed ? $actionPrefix.'.request' : $actionPrefix.'.blocked', 'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(), 'metadata' => [
                'access_mode' => $accessMode,
                'method' => $request->method(),
                'input_fields' => collect(array_keys($request->except(['_token', '_method', 'current_password', 'password', 'password_confirmation'])))
                    ->filter(fn ($field) => is_string($field))->values()->all(),
                'conversation_id' => is_object($request->route('conversation')) ? $request->route('conversation')->id : null,
            ]]);
        if (! $allowed) {
            $audit->update(['http_status' => 403]);
            abort(403, $accessMode === 'configure'
                ? 'Modo de suporte: esta operação não faz parte das configurações autorizadas.'
                : 'Modo de visualizacao: alteracoes, downloads e configuracoes estao bloqueados.');
        }
        // Session remains authenticated as the operator. Only this request resolves as target.
        Auth::guard('web')->setUser($target);
        $request->attributes->set('platform_view', $access);
        $request->attributes->set('platform_actor', $actor);
        try {
            $response = $next($request);
            $audit->update(['http_status' => $response->getStatusCode()]);

            return $response->header('Cache-Control', 'private, no-store');
        } catch (\Throwable $e) {
            $audit->update(['http_status' => method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500]);
            throw $e;
        } finally {
            Auth::guard('web')->setUser($actor);
        }
    }
}
