<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureFeatureEnabled
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(
            $request->user()?->hasFeature($feature),
            403,
            'Este recurso nao esta disponivel no plano contratado.'
        );

        return $next($request);
    }
}
