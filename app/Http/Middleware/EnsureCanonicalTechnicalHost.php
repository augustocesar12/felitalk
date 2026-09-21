<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCanonicalTechnicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $canonical = strtolower(rtrim((string) parse_url((string) config('app.url'), PHP_URL_HOST), '.'));
        $host = strtolower(rtrim($request->getHost(), '.'));
        abort_if($canonical !== '' && $host !== $canonical, 400, 'Endpoint técnico disponível somente no domínio canônico.');

        return $next($request);
    }
}
