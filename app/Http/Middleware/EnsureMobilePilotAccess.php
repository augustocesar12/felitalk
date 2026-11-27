<?php

namespace App\Http\Middleware;

use App\Services\Mobile\MobileAccessPolicy;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobilePilotAccess
{
    public function __construct(
        private readonly MobileAccessPolicy $access,
        private readonly TenantContext $tenants,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user && $this->access->allows($user), 403);
        abort_unless($user->currentAccessToken() instanceof PersonalAccessToken && $user->tokenCan('mobile'), 403);

        return $this->tenants->run((int) $user->organization_id, function () use ($request, $next): Response {
            $request->attributes->set('tenant', $this->tenants->organization());

            return $next($request);
        });
    }
}
