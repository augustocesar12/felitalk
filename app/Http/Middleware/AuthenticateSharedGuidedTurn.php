<?php

namespace App\Http\Middleware;

use App\Services\Automation\SharedGuidedGateway;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

final class AuthenticateSharedGuidedTurn
{
    public function handle(Request $request, Closure $next)
    {
        [$organization, $application] = app(SharedGuidedGateway::class)->authorizeTurn($request);
        $request->attributes->set('integration_application', $application);

        return app(TenantContext::class)->run($organization, function () use ($request, $next, $organization) {
            $request->attributes->set('tenant', $organization);

            return $next($request)->header('Cache-Control', 'no-store');
        });
    }
}
