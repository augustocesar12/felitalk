<?php

namespace App\Services\Messaging;

use App\Models\ConversationMessage;
use RuntimeException;

final class GovernorDecisionRecorder
{
    public function record(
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
                ? json_encode(array_merge($message->payload ?? [], [
                    'governor_resolution' => $decision->metadata['governor_resolution'],
                ]), JSON_THROW_ON_ERROR)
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
