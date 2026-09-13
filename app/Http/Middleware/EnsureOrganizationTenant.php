<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationTenant
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $organization = $user?->organization;

        abort_unless($user && $organization, 403, 'Sua conta nao esta vinculada a uma empresa.');
        abort_unless($organization->is_active, 403, 'A empresa vinculada a esta conta esta inativa.');

        return $next($request);
    }
}
