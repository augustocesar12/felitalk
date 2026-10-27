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
        abort_unless(in_array($organization->provisioning_status ?: 'legacy_provisioned', ['provisioned', 'legacy_provisioned'], true), 403, 'A configuração da empresa ainda está sendo processada pelo ERPRO.');
        abort_unless($organization->isCommerciallyAuthorized(), 403, 'A empresa aguarda ativacao ou regularizacao da licenca no ERPRO.');
        if ($request->hasHeader('X-Organization-ID')) {
            $expected = $request->header('X-Organization-ID');
            if (! is_string($expected) || ! preg_match('/^[1-9][0-9]*$/', $expected) || (int) $expected !== (int) $organization->id) {
                abort(response()->json(['code' => 'organization_context_changed',
                    'message' => 'A empresa em uso mudou. Atualize a página e confira a empresa antes de conectar o WhatsApp.'], 409));
            }
        }

        return $this->tenantContext->run($organization, function () use ($request, $next): Response {
            $request->attributes->set('tenant', $this->tenantContext->organization());

            return $next($request);
        });
    }
}
