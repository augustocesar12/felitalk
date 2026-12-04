<?php

namespace App\Jobs;

use App\Models\AutomationWebhook;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\PlatformSetting;
use App\Services\Messaging\AutomationEndpointPolicy;
use App\Services\Messaging\AutomationOperationsService;
use App\Services\Messaging\EventEnvelopeFactory;
use App\Services\Messaging\WebhookSignature;
use App\Services\Scheduling\GuidedAudioInput;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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
            if (! $hook?->receivesDomainEvents()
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
            $envelope = app(EventEnvelopeFactory::class)->make($event);
            if ($event->type === GuidedAudioInput::EVENT && ($hook->event_name !== GuidedAudioInput::EVENT
                || blank(data_get($envelope, 'data.body')))) {
                $delivery->update(['status' => 'cancelled']);

                return;
            }
            $body = json_encode($envelope, JSON_THROW_ON_ERROR);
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
                    'X-FeliTalk-Signature' => app(WebhookSignature::class)->sign($body, $hook->secret, $timestamp),
                    'X-FeliTalk-Signature-Version' => 'v1',
                ])->withBody($body, 'application/json')->post($hook->webhook_url);
                $status = $response->status();
                $failureReason = $response->successful() ? null : 'http_error';
            } catch (\Throwable $e) {
                $failureReason = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection_error';
            }
            $responseMs = max(1, (int) round((microtime(true) - $started) * 1000));
            $attempt = $delivery->attempts + 1;
            $success = $status >= 200 && $status < 300;
            $retryable = $status === null || in_array($status, [408, 429], true) || $status >= 500;
            $maxAttempts = max(1, (int) config('event_engine.delivery_max_attempts', 6));
            $failed = ! $success && (! $retryable || $attempt >= $maxAttempts);
            $attemptLog = $delivery->attempt_log ?? [];
            $attemptLog[] = [
                'attempt' => $attempt, 'status' => $success ? 'delivered' : ($failed ? 'failed' : 'retry_scheduled'),
                'http_status' => $status, 'duration_ms' => $responseMs, 'error' => $failureReason,
                'at' => now()->toISOString(),
            ];
            $delivery->update(['attempts' => $attempt, 'http_status' => $status,
                'status' => $success ? 'delivered' : ($failed ? 'failed' : 'pending'),
                'response_ms' => $responseMs, 'failure_reason' => $failureReason,
                'attempt_log' => $attemptLog, 'resolved_at' => $success || $failed ? now() : null,
                'available_at' => $success || $failed ? null : now()->addSeconds(min(3600, 30 * (2 ** $attempt)))]);
            if ($success) {
                app(AutomationOperationsService::class)->delivered($hook, $status, $responseMs);
            } elseif ($failed) {
                app(AutomationOperationsService::class)->failed($hook, $status, $responseMs, $failureReason ?? 'unknown', $event);
            }
        } finally {
            $lock->release();
        }
    }
}
