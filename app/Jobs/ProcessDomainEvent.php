<?php

namespace App\Jobs;

use App\Models\AutomationWebhook;
use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\PlatformSetting;
use App\Services\Messaging\IncomingMessageProcessor;
use App\Services\Messaging\OutboundMessageSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ProcessDomainEvent implements ShouldQueue
{
    use Queueable;

    public $tries = 0;

    public $timeout = 120;

    public function __construct(public int $eventId)
    {
        $this->onConnection(config('event_engine.connection'))->onQueue('events');
    }

    public function handle(): void
    {
        PlatformSetting::updateOrCreate(['key' => 'event_worker_heartbeat'], ['value' => ['at' => now()->toISOString()]]);
        $event = DomainEvent::find($this->eventId);
        if (! $event || $event->status !== 'pending') {
            return;
        }
        $lock = Cache::lock('event-conversation:'.$event->organization_id.':'.($event->conversation_id ?? $event->event_id), 180);
        if (! $lock->get()) {
            $this->release(5);

            return;
        }
        try {
            // Preserve order for conversation effects. A failed event requires operator review.
            if (DomainEvent::where('organization_id', $event->organization_id)->where('conversation_id', $event->conversation_id)
                ->where('id', '<', $event->id)->whereIn('status', ['pending', 'processing', 'failed'])->exists()) {
                return;
            }
            $event->refresh();
            if ($event->status !== 'pending') {
                return;
            }
            $event->update(['status' => 'processing']);
            $message = ConversationMessage::where('organization_id', $event->organization_id)->find($event->payload['message_id'] ?? 0);
            if ($event->type === 'message.received' && $message) {
                app(IncomingMessageProcessor::class)->process($message, $event->payload['message_data'] ?? []);
            }
            if ($event->type === 'message.send_requested' && $message) {
                app(OutboundMessageSender::class)->send($message);
            }
            if ($event->type !== 'message.send_requested' && ! str_starts_with($event->type, 'internal.')) {
                foreach (AutomationWebhook::where('organization_id', $event->organization_id)->where('is_active', true)
                    ->where('release_status', 'production')->where('environment', 'production')
                    ->whereIn('event_name', [$event->type, '*'])->get() as $hook) {
                    EventDelivery::firstOrCreate(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id]);
                }
            }
            $event->update(['status' => 'completed', 'error' => null]);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'error' => $e::class]);
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
