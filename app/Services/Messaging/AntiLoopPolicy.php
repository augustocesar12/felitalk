<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use Illuminate\Database\Eloquent\Builder;

final class AntiLoopPolicy implements GovernorPolicy
{
    public const WINDOW_SECONDS = 60;

    public const PAUSE_SECONDS = 900;

    public const MINIMUM_PAIRS = 3;

    public const VERSION = 'v1-anti-loop';

    public function __construct(private readonly AntiLoopSequenceDetector $detector) {}

    public function appliesTo(OutboundMessageIntent $intent): bool
    {
        return $this->isConversationalAutomation($intent->source->value, $intent->purpose->value);
    }

    public function evaluate(OutboundMessageIntent $intent, GovernorEvaluationContext $context): ?GovernorDecision
    {
        if (! $this->appliesTo($intent)) {
            return null;
        }

        $now = now();
        $anchor = $this->history($intent)
            ->where('direction', 'outbound')
            ->where('status', 'suppressed')
            ->where('governor_reason_code', GovernorReasonCode::AntiLoopDetected->value)
            ->where('governed_at', '>', $now->copy()->subSeconds(self::PAUSE_SECONDS))
            ->where('governed_at', '<=', $now)
            ->latest('governed_at')
            ->first(['id', 'governed_at']);

        if ($anchor) {
            return GovernorDecision::suppress(GovernorReasonCode::AntiLoopPaused, self::VERSION, [
                'anti_loop_anchor_id' => (int) $anchor->id,
                'anti_loop_until' => $anchor->governed_at->copy()->addSeconds(self::PAUSE_SECONDS)->toISOString(),
            ]);
        }

        $cutoff = $now->copy()->subSeconds(self::WINDOW_SECONDS);
        $messages = $this->history($intent)
            ->whereIn('status', ['received', 'sent', 'read', 'sending'])
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('created_at', '>=', $cutoff)
                    ->orWhere('received_at', '>=', $cutoff)
                    ->orWhere('sent_at', '>=', $cutoff)
                    ->orWhere('last_send_attempt_at', '>=', $cutoff);
            })
            ->latest('id')
            ->limit(101)
            ->get(['id', 'direction', 'sender_type', 'outbound_source', 'outbound_purpose',
                'external_message_id', 'status', 'created_at', 'received_at', 'sent_at', 'last_send_attempt_at']);

        // An incomplete history is not evidence of an alternating sequence.
        if ($messages->count() > 100) {
            return null;
        }

        $events = [];
        $seenInbound = [];
        foreach ($messages->sortBy('id') as $message) {
            $inbound = $message->direction === 'inbound';
            $timestamp = $inbound
                ? ($message->received_at ?? $message->created_at)
                : ($message->status === 'sending' ? $message->last_send_attempt_at : $message->sent_at);
            if (! $timestamp || $timestamp->lt($cutoff) || $timestamp->gt($now)) {
                continue;
            }

            $kind = 'reset';
            if ($inbound && $message->sender_type === 'contact' && filled($message->external_message_id)) {
                if (isset($seenInbound[$message->external_message_id])) {
                    continue;
                }
                $seenInbound[$message->external_message_id] = true;
                $kind = 'inbound';
            } elseif (! $inbound && $message->sender_type !== 'attendant'
                && $this->isConversationalAutomation($message->outbound_source, $message->outbound_purpose)) {
                // A sending reservation is counted conservatively until reconciled.
                $kind = 'automatic_reply';
            }

            $events[] = ['kind' => $kind, 'occurred_at' => $timestamp->timestamp, 'id' => (int) $message->id];
        }

        usort($events, static fn (array $left, array $right): int => [$left['occurred_at'], $left['id']] <=> [$right['occurred_at'], $right['id']]);

        if (! $this->detector->wouldFlag($events, $now->timestamp, self::WINDOW_SECONDS, self::MINIMUM_PAIRS)) {
            return null;
        }

        return GovernorDecision::suppress(GovernorReasonCode::AntiLoopDetected, self::VERSION, [
            'anti_loop_until' => $now->copy()->addSeconds(self::PAUSE_SECONDS)->toISOString(),
            'window_seconds' => self::WINDOW_SECONDS,
        ]);
    }

    private function history(OutboundMessageIntent $intent): Builder
    {
        return ConversationMessage::query()
            ->where('organization_id', $intent->organizationId)
            ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
            ->where('conversation_id', $intent->conversationId)
            ->where('id', '!=', $intent->messageId)
            ->whereNull('deleted_at');
    }

    private function isConversationalAutomation(?string $source, ?string $purpose): bool
    {
        return in_array($source, ['bot', 'automation', 'ai', 'integration'], true)
            && in_array($purpose, ['conversation', 'greeting', 'routing'], true);
    }
}
