<?php

namespace App\Http\Middleware;

use App\Models\EmbeddedSession;
use App\Services\WhatsApp\ConversationPermissionService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateEmbeddedSession
{
    public function handle(Request $request, Closure $next)
    {
        $grant = EmbeddedSession::with(['identity.application.organization', 'identity.user', 'conversation'])
            ->findOrFail($request->route('embedSession'));
        abort_unless($request->session()->get('embedded_grants.'.$grant->id) && $grant->consumed_at
            && $grant->expires_at->isFuture(), 401, 'Sessão expirada. Reabra o atendimento pelo sistema de origem.');
        $identity = $grant->identity;
        $app = $identity->application;
        $user = $identity->user;
        abort_unless($identity->is_active && $app->is_active && $app->organization?->is_active && $user?->is_active
            && $app->organization->isCommerciallyAuthorized()
            && $user->organization_id === $app->organization_id
            && $grant->conversation->organization_id === $app->organization_id
            && in_array($grant->parent_origin, $app->allowed_origins ?? [], true)
            && in_array('read', $app->permissions ?? [], true), 403);
        $conversation = $request->route('conversation');
        abort_unless((int) ($conversation?->id ?? $conversation) === $grant->conversation_id, 403);
        abort_unless(app(ConversationPermissionService::class)->canView($user, $grant->conversation), 403);
        $permission = $request->isMethod('GET') ? 'read'
            : ($request->routeIs('embed.conversations.messages.*', 'embed.conversations.attachments.store') ? 'reply' : 'manage');
        abort_unless(in_array($permission, $app->permissions ?? [], true), 403);

        // Request-only identity: never signs an external user into the full portal.
        $previousGuard = Auth::getDefaultDriver();
        Auth::shouldUse('embed');
        Auth::guard('embed')->setUser($user);
        $request->attributes->set('embed_grant', $grant);
        $request->route()->forgetParameter('embedSession');
        try {
            $response = app(TenantContext::class)->run((int) $app->organization_id,
                fn () => $next($request));
        } finally {
            Auth::guard('embed')->forgetUser();
            Auth::shouldUse($previousGuard);
        }
        if ($response->isRedirection()) {
            $response->headers->set('Location', route('embed.conversations.show', [$grant->id, $grant->conversation_id]));
        }
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self' ".$grant->parent_origin);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->remove('X-Frame-Options');

        return $response;
    }
}
