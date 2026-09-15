<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class MeasureConversationSync
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('conversations/sync', 'conversations/*/messages/latest', 'embed/*/conversations/*/messages/latest')) {
            return $next($request);
        }
        $sample = (object) ['queries' => 0, 'db_ms' => 0.0];
        $request->attributes->set('sync_measurement', $sample);
        $started = hrtime(true);
        $status = 500;
        $response = null;
        try {
            $response = $next($request);
            $status = $response->getStatusCode();

            return $response;
        } catch (Throwable $exception) {
            $status = method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500;
            throw $exception;
        } finally {
            $payload = $response ? json_decode($response->getContent(), true) : [];
            $changes = count($payload['changes'] ?? $payload['messages'] ?? []);
            $empty = $status === 200 && $changes === 0 && ! ($payload['full_sync'] ?? false)
                && ! ($payload['requires_full_sync'] ?? false) && empty($payload['watched_messages']);
            $request->attributes->remove('sync_measurement');
            try {
                Log::channel('sync')->info('sync_request', [
                    'timestamp' => now()->toISOString(),
                    'endpoint' => $request->is('conversations/sync') ? 'feed' : 'messages',
                    'status' => $status,
                    'sync_requests_total' => 1,
                    'sync_empty_total' => (int) $empty,
                    'sync_changes_total' => $changes,
                    'sync_errors_total' => (int) ($status >= 400),
                    'sync_duration_ms' => round((hrtime(true) - $started) / 1e6, 3),
                    'sync_db_duration_ms' => round($sample->db_ms, 3),
                    'sync_query_count' => $sample->queries,
                    'sync_response_bytes' => $response ? strlen($response->getContent()) : 0,
                ]);
            } catch (Throwable) {
                // A metrics sink must never prevent the operator from receiving data.
            }
            $response?->headers->set('Cache-Control', 'private, no-store');
        }
    }
}
