<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobilePilotAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->isSuperAdmin(), 403);
        abort_unless($user->currentAccessToken() instanceof PersonalAccessToken && $user->tokenCan('mobile'), 403);
        abort_unless(in_array((int) $user->organization_id, config('mobile.pilot_organization_ids'), true), 403);
        abort_unless($user->organization?->is_active && $user->organization->isCommerciallyAuthorized(), 403);

        return $next($request);
    }
}
