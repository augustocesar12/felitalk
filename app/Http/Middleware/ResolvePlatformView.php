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
        $allowed = $request->isMethod('GET') && $request->routeIs(
            'conversations.index', 'conversations.refresh', 'conversations.show', 'conversations.messages.latest',
            'crm.index', 'reports.index', 'settings.contacts.index', 'notifications.index', 'notifications.poll', 'help.index'
        );
        $audit = PlatformAuditLog::create(['actor_id' => $actor->id, 'target_user_id' => $target->id,
            'organization_id' => $access->organization_id, 'access_session_id' => $access->id,
            'action' => $allowed ? 'view.request' : 'view.blocked', 'route' => $request->route()?->getName(),
            'ip_address' => $request->ip(), 'metadata' => ['conversation_id' => is_object($request->route('conversation')) ? $request->route('conversation')->id : null]]);
        if (! $allowed) {
            $audit->update(['http_status' => 403]);
            abort(403, 'Modo de visualizacao: alteracoes, downloads e configuracoes estao bloqueados.');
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
