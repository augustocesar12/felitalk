<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AddRequestCorrelation
{
    public function handle(Request $request, Closure $next): Response
    {
        $provided = (string) $request->headers->get('X-Request-ID', '');
        $requestId = preg_match('/\A[A-Za-z0-9._-]{8,128}\z/', $provided) === 1
            ? $provided
            : (string) Str::uuid();
        $correlationId = (string) $request->headers->get('X-Correlation-ID', '');

        if (preg_match('/\A[A-Za-z0-9._-]{8,128}\z/', $correlationId) !== 1) {
            $correlationId = $requestId;
        }

        $request->attributes->set('request_id', $requestId);
        $request->attributes->set('correlation_id', $correlationId);
        Log::shareContext([
            'request_id' => $requestId,
            'correlation_id' => $correlationId,
        ]);

        $response = $next($request);
        $response->headers->set('X-Request-ID', $requestId);
        $response->headers->set('X-Correlation-ID', $correlationId);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $sharedContext = Log::sharedContext();
        $remainingContext = is_array($sharedContext)
            ? Arr::except($sharedContext, ['request_id', 'correlation_id'])
            : [];

        Log::withoutContext(['request_id', 'correlation_id']);
        Log::flushSharedContext();

        if ($remainingContext !== []) {
            Log::shareContext($remainingContext);
        }
    }
}
