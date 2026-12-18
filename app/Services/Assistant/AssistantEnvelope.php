<?php

namespace App\Services\Assistant;

final readonly class AssistantEnvelope
{
    public function __construct(
        public string $id,
        public string $chat,
        public string $sender,
        public bool $group,
        public bool $mentioned,
        public string $body,
        public ?array $media = null,
    ) {}

    public static function userJid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = preg_replace('/:\d+(?=@)/', '', strtolower(trim($value)));

        return preg_match('/^[0-9]{5,25}@(s\.whatsapp\.net|lid|c\.us)$/D', $value) === 1
            ? str_replace('@c.us', '@s.whatsapp.net', $value) : null;
    }

    public static function groupJid(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return preg_match('/^[0-9]{5,30}(?:-[0-9]{1,20})?@g\.us$/D', $value) === 1 ? $value : null;
    }

    public static function parse(array $payload, string $botJid, ?string &$reason = null): ?self
    {
        $reason = null;
        // Native Go only: fail closed on missing fields, updates, history, channels or broadcasts.
        if (! is_string($payload['event'] ?? null) || strtolower($payload['event']) !== 'message') {
            $reason = 'event_type';

            return null;
        }
        $info = data_get($payload, 'data.Info');
        $message = data_get($payload, 'data.Message');
        if (! is_array($info) || ! is_array($message)) {
            $reason = 'invalid_payload_shape';

            return null;
        }
        if (($info['IsFromMe'] ?? null) !== false || ! is_bool($info['IsGroup'] ?? null)) {
            $reason = 'invalid_direction_or_group_flag';

            return null;
        }
        $id = $info['ID'] ?? null;
        if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,150}$/D', $id)) {
            $reason = 'invalid_message_id';

            return null;
        }
        $group = $info['IsGroup'];
        $chat = $group ? self::groupJid($info['Chat'] ?? null) : self::userJid($info['Chat'] ?? null);
        $sender = self::userJid($info['Sender'] ?? null);
        $alt = self::userJid($info['SenderAlt'] ?? null);
        // Prefer the verified phone identity supplied by the provider, never derive a phone from a LID.
        if ($sender && str_ends_with($sender, '@lid') && $alt && str_ends_with($alt, '@s.whatsapp.net')) {
            $sender = $alt;
        }
        $bot = self::userJid($botJid);
        if (! $chat || ! $sender || ! $bot) {
            $reason = $chat === null ? 'invalid_chat' : ($sender === null ? 'invalid_sender' : 'invalid_bot');

            return null;
        }
        if (in_array($bot, [$sender, $alt], true)) {
            $reason = 'sender_is_bot';

            return null;
        }
        if (! $group && ! in_array($chat, [$sender, $alt], true)) {
            $reason = 'direct_chat_mismatch';

            return null;
        }
        $node = null;
        $kind = null;
        foreach (['extendedTextMessage', 'imageMessage', 'documentMessage', 'audioMessage'] as $type) {
            if (is_array($message[$type] ?? null)) {
                if ($node !== null) {
                    $reason = 'multiple_message_types';

                    return null;
                }
                $node = $message[$type];
                $kind = $type;
            }
        }
        $node ??= [];
        $mentions = $node['contextInfo']['mentionedJID'] ?? [];
        $mentioned = is_array($mentions) && in_array($bot, array_map(self::userJid(...), $mentions), true);
        $body = $node['text'] ?? $node['caption'] ?? $message['conversation'] ?? '';
        if (! is_string($body)) {
            $reason = 'invalid_body_type';

            return null;
        }
        $media = null;
        if (in_array($kind, ['imageMessage', 'documentMessage', 'audioMessage'], true)) {
            // Retain only the minimal provider download descriptor; not quoted messages or inline base64.
            $allowed = array_intersect_key($node, array_flip(['URL', 'url', 'directPath', 'mediaKey', 'fileSHA256', 'fileEncSHA256', 'fileLength', 'mimetype', 'mediaKeyTimestamp', 'PTT', 'seconds']));
            $media = ['kind' => $kind, 'descriptor' => [$kind => $allowed]];
        } elseif ($kind === null && ! isset($message['conversation'])) {
            $reason = 'unsupported_message_type';

            return null;
        }

        return new self($id, $chat, $sender, $group, $mentioned, mb_substr($body, 0, 8000), $media);
    }

    public function key(int $channel): string
    {
        return hash('sha256', $channel.'|'.$this->chat.'|'.$this->id);
    }
}
