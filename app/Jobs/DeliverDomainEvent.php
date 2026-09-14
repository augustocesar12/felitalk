<?php

namespace App\Jobs;

use App\Models\AutomationWebhook;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\PlatformSetting;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Messaging\AutomationOperationsService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class DeliverDomainEvent implements ShouldQueue
{
    use Queueable;

    public $tries = 1;

    public $timeout = 30;

    public function __construct(public int $deliveryId, public ?int $organizationId = null)
    {
        $this->onConnection(config('event_engine.connection'))->onQueue('automations');
    }

    public function handle(?TenantContext $tenantContext = null): void
    {
        $tenantContext ??= app(TenantContext::class);
        PlatformSetting::updateOrCreate(['key' => 'automation_worker_heartbeat'], ['value' => ['at' => now()->toISOString()]]);
        $delivery = EventDelivery::query()->with('event')->find($this->deliveryId);
        $event = $delivery?->event;
        if (! $event || ($this->organizationId !== null && (int) $event->organization_id !== $this->organizationId)) {
            return;
        }

        $tenantContext->run((int) $event->organization_id, fn () => $this->deliver());
    }

    private function deliver(): void
    {
        $lock = Cache::lock('event-delivery:'.$this->deliveryId, 60);
        if (! $lock->get()) {
            return;
        }
        try {
            $delivery = EventDelivery::find($this->deliveryId);
            if (! $delivery || $delivery->status !== 'pending' || $delivery->available_at?->isFuture()) {
                return;
            }
            $hook = AutomationWebhook::find($delivery->automation_webhook_id);
            $event = DomainEvent::find($delivery->domain_event_id);
            if (! $hook?->is_active || $hook->environment !== 'production' || $hook->release_status !== 'production'
                || ! $event || $hook->organization_id !== $event->organization_id) {
                $delivery->update(['status' => 'cancelled']);

                return;
            }
            if ($event->status !== 'completed') {
                return;
            }
            if (! app(AutomationEndpointPolicy::class)->accepts($hook->webhook_url) || ! $hook->secret) {
                $delivery->update(['status' => 'failed', 'failure_reason' => 'endpoint_policy', 'resolved_at' => null]);
                app(AutomationOperationsService::class)->failed($hook, null, 0, 'endpoint_policy', $event);

                return;
            }
            if (! $hook->organization->hasFeature('automation_advanced')) {
                $delivery->update(['status' => 'cancelled']);

                return;
            }
            $message = ConversationMessage::where('organization_id', $event->organization_id)->find($event->payload['message_id'] ?? 0);
            $body = json_encode([
                'schema_version' => 1, 'event_id' => $event->event_id, 'type' => $event->type,
                'organization_id' => $event->organization_id, 'conversation_id' => $event->conversation_id,
                'occurred_at' => $event->created_at->toISOString(),
                'automation' => Arr::only(($hook->organization->settings ?? [])['automation_configuration'] ?? [],
                    ['operation_mode', 'default_department_id', 'human_handoff_after']),
                // Never expose provider payloads, credentials or internal message_data.
                'data' => $message ? $message->only(['id', 'body', 'message_type', 'direction', 'status', 'contact_phone']) : $event->payload,
            ], JSON_THROW_ON_ERROR);
            $timestamp = (string) time();
            $status = null;
            $failureReason = null;
            $started = microtime(true);
            $automationSettings = ($hook->organization->settings ?? [])['automation_configuration'] ?? [];
            $requestTimeout = min(60, max(5, (int) ($automationSettings['request_timeout_seconds'] ?? 20)));
            try {
                $response = Http::connectTimeout(min(5, $requestTimeout))->timeout($requestTimeout)->withoutRedirecting()->withHeaders([
                    'X-FeliTalk-Event-Id' => $event->event_id,
                    'X-FeliTalk-Timestamp' => $timestamp,
                    'X-FeliTalk-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $hook->secret),
                ])->withBody($body, 'application/json')->post($hook->webhook_url);
                $status = $response->status();
                $failureReason = $response->successful() ? null : 'http_error';
            } catch (\Throwable $e) {
                $failureReason = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection_error';
            }
            $responseMs = max(1, (int) round((microtime(true) - $started) * 1000));
            $attempt = $delivery->attempts + 1;
            $success = $status >= 200 && $status < 300;
            $delivery->update(['attempts' => $attempt, 'http_status' => $status,
                'status' => $success ? 'delivered' : ($attempt >= 6 ? 'failed' : 'pending'),
                'response_ms' => $responseMs, 'failure_reason' => $failureReason,
                'available_at' => $success ? null : now()->addSeconds(min(3600, 30 * (2 ** $attempt)))]);
            if ($success) {
                app(AutomationOperationsService::class)->delivered($hook, $status, $responseMs);
            } elseif ($attempt >= 6) {
                app(AutomationOperationsService::class)->failed($hook, $status, $responseMs, $failureReason ?? 'unknown', $event);
            }
        } finally {
            $lock->release();
        }
    }
}
