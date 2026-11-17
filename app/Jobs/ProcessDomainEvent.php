<?php

namespace App\Jobs;

use App\Models\AutomationWebhook;
use App\Models\Conversation;
use App\Models\ConversationChange;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\PlatformSetting;
use App\Services\Messaging\IncomingMessageProcessor;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Messaging\OutboundDispatchService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessDomainEvent implements ShouldQueue
{
    use Queueable;

    /**
     * Domain failures are persisted for explicit replay. Automatic retries can
     * repeat partial provider effects, so a poison event gets one worker try.
     */
    public $tries = 1;

    public $timeout = 120;

    public $failOnTimeout = true;

    public function __construct(public int $eventId, public ?int $organizationId = null)
    {
        $this->onConnection(config('event_engine.connection'))->onQueue('events');
    }

    public function handle(?TenantContext $tenantContext = null): void
    {
        $tenantContext ??= app(TenantContext::class);
        PlatformSetting::updateOrCreate(['key' => 'event_worker_heartbeat'], ['value' => ['at' => now()->toISOString()]]);
        $event = DomainEvent::query()
            ->when($this->organizationId !== null, fn ($query) => $query->where('organization_id', $this->organizationId))
            ->find($this->eventId);
        if (! $event || $event->status !== 'pending') {
            return;
        }

        if ($event->type === 'message.received') {
            $jobStartedAt = now();
            $changeId = ConversationChange::query()
                ->where('organization_id', $event->organization_id)
                ->where('message_id', $event->payload['message_id'] ?? 0)
                ->latest('id')
                ->value('id');
            if ($changeId) {
                ConversationChange::query()->whereKey($changeId)->update(['job_started_at' => $jobStartedAt]);
            }
            Log::channel('realtime')->info('Inbound domain event worker started.', [
                'stage' => 'job_started',
                'organization_id' => $event->organization_id,
                'conversation_id' => $event->conversation_id,
                'message_id' => $event->payload['message_id'] ?? null,
                'correlation_id' => $event->payload['correlation_id'] ?? null,
                'event_created_at' => $event->created_at?->toISOString(),
                'job_started_at' => $jobStartedAt->toISOString(),
                'queue_lag_ms' => $event->created_at?->diffInMilliseconds($jobStartedAt),
            ]);
        }

        $tenantContext->run((int) $event->organization_id, fn () => $this->process($event));
    }

    private function process(DomainEvent $event): void
    {
        $lock = Cache::lock('event-conversation:'.$event->organization_id.':'.($event->conversation_id ?? $event->event_id), 180);
        if (! $lock->get()) {
            $this->release(5);

            return;
        }
        try {
            // Preserve order for conversation effects. A failed event requires operator review.
            $reopenEventFloorId = (int) data_get(
                Conversation::query()
                    ->where('organization_id', $event->organization_id)
                    ->find($event->conversation_id)?->metadata,
                'reopen_domain_event_floor_id',
                0
            );
            if ($reopenEventFloorId > 0 && $event->id <= $reopenEventFloorId) {
                $event->update(['status' => 'completed', 'error' => 'superseded_by_reopen']);

                return;
            }
            if (DomainEvent::where('organization_id', $event->organization_id)->where('conversation_id', $event->conversation_id)
                ->where('id', '<', $event->id)
                ->when($reopenEventFloorId > 0, fn ($query) => $query->where('id', '>', $reopenEventFloorId))
                ->whereIn('status', ['pending', 'processing', 'failed'])->exists()) {
                return;
            }
            $event->refresh();
            if ($event->status !== 'pending') {
                return;
            }
            $event->update(['status' => 'processing']);
            $message = ConversationMessage::where('organization_id', $event->organization_id)->find($event->payload['message_id'] ?? 0);
            if ($event->type === 'message.received' && $message) {
                $instance = $message->whatsappInstance;
                if (! $instance || ! app(MessagingAccessPolicy::class)->allows($instance)) {
                    // A license may be revoked after receipt but before this queued event runs.
                    // Do not run auto-replies, payment/menu flows or automation delivery.
                    $event->update(['status' => 'completed', 'error' => 'entitlement_denied']);

                    return;
                }
            }
            if ($event->type === 'message.received' && $message) {
                app(IncomingMessageProcessor::class)->process($message, $event->payload['message_data'] ?? []);
            }
            if ($event->type === 'message.send_requested' && $message) {
                app(OutboundDispatchService::class)->dispatch($message);
            }
            $deliveries = collect();
            if ($event->type !== 'message.send_requested' && ! str_starts_with($event->type, 'internal.')) {
                $deliveries = AutomationWebhook::query()
                    ->eligibleForDomainEvent((int) $event->organization_id, $event->type)
                    ->get()
                    ->map(fn (AutomationWebhook $hook) => EventDelivery::firstOrCreate([
                        'domain_event_id' => $event->id,
                        'automation_webhook_id' => $hook->id,
                    ], ['status' => 'pending']));
            }
            $event->update(['status' => 'completed', 'error' => null]);
            $deliveries->where('status', 'pending')->each(function (EventDelivery $delivery) use ($event) {
                try {
                    DeliverDomainEvent::dispatch($delivery->id, (int) $event->organization_id);
                } catch (\Throwable) {
                    report(new \RuntimeException('Delivery persisted; queue unavailable. Delivery '.$delivery->id));
                }
            });
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'error' => $e::class]);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
