<?php

namespace App\Http\Middleware;

use App\Models\IntegrationApplication;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AuthenticateIntegration
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next)
    {
        $app = IntegrationApplication::where('client_id', $request->header('X-Client-Id', ''))->first();
        $secret = $request->bearerToken();
        abort_unless($app && $secret && $app->is_active && ! $app->expires_at?->isPast() && $app->organization?->is_active
            && hash_equals($app->secret_hash, hash('sha256', $secret)), 401, 'Credenciais de integração inválidas.');
        abort_unless($app->organization->isCommerciallyAuthorized(), 403, 'Licenca ERPRO inativa.');
        abort_if(($app->allowed_ips ?? []) !== [] && ! in_array($request->ip(), $app->allowed_ips, true), 403, 'IP não autorizado para esta credencial.');
        $rateKey = 'integration:'.$app->id;
        $limit = max(1, min(600, (int) ($app->rate_limit_per_minute ?? 60)));
        abort_if(RateLimiter::tooManyAttempts($rateKey, $limit), 429, 'Limite da credencial excedido.');
        RateLimiter::hit($rateKey, 60);
        $app->update(['last_used_at' => now()]);
        $request->attributes->set('integration_application', $app);

        return $this->tenantContext->run($app->organization, function () use ($request, $next) {
            $request->attributes->set('tenant', $this->tenantContext->organization());

            return $next($request)->header('Cache-Control', 'no-store');
        });
    }
}
