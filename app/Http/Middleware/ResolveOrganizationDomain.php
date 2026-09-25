<?php

namespace App\Http\Middleware;

use App\Models\OrganizationDomain;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveOrganizationDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->bound('domain.organization')) {
            app()->forgetInstance('domain.organization');
        }

        $host = strtolower(rtrim($request->getHost(), '.'));
        $domain = OrganizationDomain::query()
            ->with('organization')
            ->where('domain', $host)
            ->where('status', 'active')
            ->first();

        $platformHosts = collect(config('app.trusted_hosts', []))
            ->push(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->push('localhost')
            ->push('127.0.0.1')
            ->filter()
            ->map(fn ($allowedHost) => strtolower(rtrim((string) $allowedHost, '.')));

        $isLocalDevelopmentHost = in_array((string) config('app.env'), ['local', 'testing'], true)
            && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test'));

        abort_if(! $domain && ! $platformHosts->contains($host) && ! $isLocalDevelopmentHost, 400, 'Host não autorizado.');

        if ($domain) {
            abort_unless($domain->organization?->is_active, 404);
            $request->attributes->set('domain_organization', $domain->organization);
            app()->instance('domain.organization', $domain->organization);

            $user = $request->user();
            $isAccountRecovery = $request->routeIs('password.reset.form', 'password.update', 'verification.verify', 'logout');
            if ($user && ! $user->isSuperAdmin() && $user->organization_id !== $domain->organization_id && ! $isAccountRecovery) {
                abort(403, 'Esta conta não pertence à empresa deste domínio.');
            }
        }

        return $next($request);
    }
}
