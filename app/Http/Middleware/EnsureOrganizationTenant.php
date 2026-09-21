<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOrganizationTenant
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $organization = $user?->organization;

        abort_unless($user && $organization, 403, 'Sua conta nao esta vinculada a uma empresa.');
        abort_unless($organization->is_active, 403, 'A empresa vinculada a esta conta esta inativa.');
        abort_unless($organization->isCommerciallyAuthorized(), 403, 'A empresa aguarda ativacao ou regularizacao da licenca no ERPRO.');

        return $this->tenantContext->run($organization, function () use ($request, $next): Response {
            $request->attributes->set('tenant', $this->tenantContext->organization());

            return $next($request);
        });
    }
}
