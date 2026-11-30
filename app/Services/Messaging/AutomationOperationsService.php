<?php

namespace App\Services\Messaging;

use App\Models\AutomationWebhook;
use App\Models\DomainEvent;
use App\Models\PlatformAlert;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AutomationOperationsService
{
    public function test(AutomationWebhook $hook): array
    {
        if (! app(AutomationEndpointPolicy::class)->accepts($hook->webhook_url)) {
            return $this->storeTest($hook, false, null, 0, 'host_not_authorized');
        }

        $eventId = (string) Str::uuid();
        $body = json_encode(['schema_version' => 1, 'event_id' => $eventId, 'type' => 'automation.test',
            'organization_id' => $hook->organization_id, 'conversation_id' => null, 'occurred_at' => now()->toISOString(),
            'data' => ['test' => true, 'message' => 'Teste de conectividade do FeliTalk. Nenhuma mensagem ou conversa foi criada.']], JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $started = microtime(true);
        $status = null;
        $reason = null;
        try {
            $response = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->withHeaders([
                'X-FeliTalk-Event-Id' => $eventId, 'X-FeliTalk-Timestamp' => $timestamp,
                'X-FeliTalk-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $hook->secret),
                'X-FeliTalk-Signature-Version' => 'v1',
                'X-FeliTalk-Test' => 'true',
            ])->withBody($body, 'application/json')->post($hook->webhook_url);
            $status = $response->status();
            $reason = $response->successful() ? null : 'http_error';
        } catch (\Throwable $e) {
            $reason = match (true) {
                str_contains(strtolower($e->getMessage()), 'timed out') => 'timeout',
                default => 'connection_error',
            };
        }
        $milliseconds = max(1, (int) round((microtime(true) - $started) * 1000));

        return $this->storeTest($hook, $status !== null && $status >= 200 && $status < 300, $status, $milliseconds, $reason);
    }

    public function delivered(AutomationWebhook $hook, ?int $httpStatus, int $responseMs): void
    {
        $hook->update(['consecutive_failures' => 0, 'last_http_status' => $httpStatus, 'last_response_ms' => $responseMs]);
        PlatformAlert::where('automation_webhook_id', $hook->id)->where('type', 'automation.delivery_failed')->whereNull('resolved_at')
            ->update(['resolved_at' => now()]);
    }

    public function failed(AutomationWebhook $hook, ?int $httpStatus, int $responseMs, string $reason, ?DomainEvent $event = null): void
    {
        $hook->increment('consecutive_failures');
        $hook->update(['last_http_status' => $httpStatus, 'last_response_ms' => $responseMs]);
        $hook->refresh();
        $settings = $hook->organization->settings ?? [];
        $automation = $settings['automation_configuration'] ?? [];
        $threshold = min(20, max(1, (int) ($automation['failure_threshold'] ?? 3)));
        if ($hook->consecutive_failures < $threshold) {
            return;
        }

        PlatformAlert::firstOrCreate([
            'automation_webhook_id' => $hook->id, 'type' => 'automation.delivery_failed', 'resolved_at' => null,
        ], [
            'organization_id' => $hook->organization_id, 'severity' => 'critical',
            'title' => 'Falhas consecutivas no n8n',
            'message' => "O receptor {$hook->name} atingiu {$hook->consecutive_failures} falhas consecutivas.",
            'metadata' => ['http_status' => $httpStatus, 'reason' => $reason, 'threshold' => $threshold],
        ]);

        $action = $automation['fallback_action'] ?? 'internal';
        if ($action === 'internal') {
            $settings['automation_engine'] = 'internal';
            $hook->organization->update(['settings' => $settings]);
        } elseif ($action === 'disable_receiver') {
            $hook->update(['is_active' => false]);
            $settings['automation_engine'] = 'internal';
            $hook->organization->update(['settings' => $settings]);
        } elseif ($action === 'human_handoff') {
            $conversation = $event?->conversation_id
                ? $hook->organization->conversations()->find($event->conversation_id)
                : null;
            if ($conversation) {
                $departmentId = $automation['default_department_id'] ?? null;
                $validDepartment = $departmentId && $hook->organization->departments()->whereKey($departmentId)->where('is_active', true)->exists();
                $conversation->update(['status' => 'waiting', 'assigned_user_id' => null,
                    'current_department_id' => $validDepartment ? $departmentId : $conversation->current_department_id]);
            }
            $settings['automation_engine'] = 'internal';
            $hook->organization->update(['settings' => $settings]);
        }
    }

    private function storeTest(AutomationWebhook $hook, bool $success, ?int $status, int $milliseconds, ?string $reason): array
    {
        $hook->update(['last_tested_at' => now(), 'last_test_status' => $success ? 'success' : 'failed',
            'last_http_status' => $status, 'last_response_ms' => $milliseconds]);

        return ['success' => $success, 'http_status' => $status, 'response_ms' => $milliseconds, 'reason' => $reason];
    }
}
