<?php

namespace App\Services\Assistant;

use Illuminate\Support\Facades\Log;

final class AssistantIngressDiagnostics
{
    public static function rejected(int $channelId, string $reason, array $details = []): void
    {
        if (config('assistant.ingress_diagnostics')) {
            Log::info('Assistant webhook event discarded.', [
                'channel_id' => $channelId,
                'reason' => $reason,
                'details' => $details,
            ]);
        }
    }

    public static function envelopeSummary(array $payload): array
    {
        $info = data_get($payload, 'data.Info');
        $message = data_get($payload, 'data.Message');
        $sender = AssistantEnvelope::userJid(is_array($info) ? ($info['Sender'] ?? null) : null);
        $chat = is_array($info) ? ($info['Chat'] ?? null) : null;

        return [
            'message_event' => is_string($payload['event'] ?? null) && strtolower($payload['event']) === 'message',
            'info_present' => is_array($info),
            'message_present' => is_array($message),
            'from_me' => is_bool($info['IsFromMe'] ?? null) ? $info['IsFromMe'] : null,
            'is_group' => is_bool($info['IsGroup'] ?? null) ? $info['IsGroup'] : null,
            'group_jid_valid' => AssistantEnvelope::groupJid($chat) !== null,
            'sender_valid' => $sender !== null,
            'sender_is_lid' => $sender !== null && str_ends_with($sender, '@lid'),
            'sender_alt_valid' => AssistantEnvelope::userJid(is_array($info) ? ($info['SenderAlt'] ?? null) : null) !== null,
            'message_id_present' => is_string($info['ID'] ?? null) && $info['ID'] !== '',
        ];
    }
}
