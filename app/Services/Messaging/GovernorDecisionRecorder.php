<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class GovernorDecisionRecorder
{
    public function record(
        ConversationMessage $message,
        OutboundMessageIntent $intent,
        GovernorDecision $decision,
    ): void {
        if ($decision->reason === GovernorReasonCode::AntiLoopDetected && $decision->type === GovernorDecisionType::Suppress) {
            DB::transaction(function () use ($message, $intent, $decision): void {
                $event = app(AntiLoopPauseService::class)->recordDetection($intent);
                // The persisted pause event is the single source of truth for expiry.
                $metadata = array_merge($decision->metadata, [
                    'anti_loop_until' => $event->created_at->copy()->addSeconds(AntiLoopPolicy::PAUSE_SECONDS)->toISOString(),
                    'anti_loop_anchor_id' => (int) $event->metadata['anchor_message_id'],
                ]);
                $this->persist($message, $intent, GovernorDecision::suppress($decision->reason, $decision->policyVersion, $metadata));
            }, 1);

            return;
        }

        $this->persist($message, $intent, $decision);
    }

    private function persist(
        ConversationMessage $message,
        OutboundMessageIntent $intent,
        GovernorDecision $decision,
    ): void {
        $attributes = array_filter([
            'outbound_source' => $intent->source->value,
            'outbound_purpose' => $intent->purpose->value,
            'outbound_priority' => $intent->priority->value,
            'governor_status' => $decision->type === GovernorDecisionType::Suppress
                ? GovernorStatus::Suppressed->value
                : GovernorStatus::Allowed->value,
            'governor_reason_code' => $decision->reason->value,
            'governor_policy_version' => $decision->policyVersion,
            'governed_at' => now(),
            'payload' => isset($decision->metadata['governor_resolution'])
                ? json_encode(array_merge(array_diff_key($message->payload ?? [], array_flip([
                    'governor_policy_exemptions', 'governor_automation_state', 'governor_anti_loop',
                ])), array_filter([
                    'governor_resolution' => $decision->metadata['governor_resolution'],
                    'governor_policy_exemptions' => $decision->metadata['policy_exemptions'] ?? null,
                    'governor_automation_state' => $decision->metadata['automation_state'] ?? null,
                    'governor_anti_loop' => isset($decision->metadata['anti_loop_until']) ? [
                        'until' => $decision->metadata['anti_loop_until'],
                        'anchor_id' => $decision->metadata['anti_loop_anchor_id'] ?? null,
                        'shadow' => $decision->type === GovernorDecisionType::Allow,
                        ...(isset($decision->metadata['anti_loop_context']) ? ['context' => $decision->metadata['anti_loop_context']] : []),
                    ] : null,
                ], static fn (mixed $value): bool => $value !== null)), JSON_THROW_ON_ERROR)
                : null,
            'status' => $decision->type === GovernorDecisionType::Suppress ? 'suppressed' : null,
        ], static fn (mixed $value): bool => $value !== null);
        if (isset($decision->metadata['governor_resolution'])) {
            // Shadow observations retain their fingerprint for simulation. The
            // effective query explicitly excludes them after ENFORCE begins.
            $attributes['deduplication_fingerprint'] = data_get(
                $decision->metadata, 'governor_resolution.policies.duplicate_suppression',
            ) === GovernorMode::Off->value ? null : ($decision->metadata['fingerprint'] ?? null);
        } elseif (isset($decision->metadata['fingerprint'])) {
            $attributes['deduplication_fingerprint'] = $decision->metadata['fingerprint'];
        }

        $updated = ConversationMessage::query()
            ->whereKey($message->id)
            ->where('organization_id', $intent->organizationId)
            ->where('conversation_id', $intent->conversationId)
            ->where('whatsapp_instance_id', $intent->whatsappInstanceId)
            ->where('direction', 'outbound')
            ->whereNull('deleted_at')
            ->update($attributes);

        if ($updated !== 1) {
            throw new RuntimeException('The Governor decision could not be recorded for the tenant-scoped message.');
        }

        $message->refresh();
    }
}
