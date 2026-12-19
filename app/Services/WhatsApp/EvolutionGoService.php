<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Storage\AttachmentStorageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class EvolutionGoService
{
    public function __construct(private readonly AttachmentStorageService $attachmentStorage) {}

    private function assertOutboundAllowed(WhatsappInstance $instance): void
    {
        if (! app(MessagingAccessPolicy::class)->allows($instance, true)) {
            throw new \RuntimeException('WhatsApp outbound operation is not authorized.');
        }
    }

    public function testInstanceConnection(WhatsappInstance $instance): array
    {
        $settings = $instance->settings ?? [];
        $nativeGo = ($settings['driver'] ?? null) === 'evolution_go_native';
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        if (($settings['driver'] ?? null) === 'evolution_go_native') {
            return $this->testNativeGoConnection($instance, $timeoutSeconds);
        }

        $connectionStatePath = $settings['instance_test_path'] ?? '/instance/connectionState/{instance}';
        $connectionStateEndpoint = rtrim($instance->base_url, '/').str_replace('{instance}', $instance->instance_key, $connectionStatePath);

        try {
            $response = Http::withHeaders([
                'apikey' => $instance->api_key,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->get($connectionStateEndpoint);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go instance connectionState request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'instance_key' => $instance->instance_key,
                'endpoint' => $connectionStateEndpoint,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $responseBody = $response->json() ?? $response->body();
        $normalizedStatus = $this->normalizeInstanceStatusFromResponse($responseBody);

        if ($response->successful()) {
            return [
                'ok' => true,
                'status' => $response->status(),
                'body' => $responseBody,
                'endpoint' => $connectionStateEndpoint,
                'instance_status' => $normalizedStatus,
            ];
        }

        $fallbackPath = $settings['instance_list_path'] ?? '/instance/fetchInstances';
        $fallbackEndpoint = rtrim($instance->base_url, '/').$fallbackPath;

        try {
            $fallbackResponse = Http::withHeaders([
                'apikey' => $instance->api_key,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->get($fallbackEndpoint);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go instance fetchInstances request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'instance_key' => $instance->instance_key,
                'endpoint' => $fallbackEndpoint,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => $response->status(),
                'body' => $responseBody,
                'endpoint' => $connectionStateEndpoint,
                'instance_status' => $normalizedStatus,
            ];
        }

        $fallbackBody = $fallbackResponse->json() ?? $fallbackResponse->body();
        $matchedInstance = $this->findInstanceInListing($fallbackBody, $instance->instance_key);
        $fallbackStatus = $this->normalizeInstanceStatusFromResponse($matchedInstance ?? $fallbackBody);

        return [
            'ok' => $fallbackResponse->successful() && $matchedInstance !== null,
            'status' => $fallbackResponse->status(),
            'body' => $matchedInstance ?? $fallbackBody,
            'endpoint' => $matchedInstance !== null ? $fallbackEndpoint : $connectionStateEndpoint,
            'instance_status' => $fallbackStatus,
        ];
    }

    public function parseIncomingMessage(array $payload): array
    {
        $data = $payload['data'] ?? $payload;

        if (! is_array($data)) {
            $data = [];
        }

        if (is_array($data['Info'] ?? $data['info'] ?? null)) {
            return $this->parseNativeGoIncomingMessage($payload, $data);
        }

        $message = $data['message'] ?? $data['Message'] ?? [];
        $message = is_array($message) ? $message : [];
        $key = $data['key'] ?? $message['key'] ?? [];
        $key = is_array($key) ? $key : [];

        $jidCandidates = [
            $key['remoteJid'] ?? null,
            $key['remoteJID'] ?? null,
            $key['participant'] ?? null,
            $data['senderAlt'] ?? null,
            $data['SenderAlt'] ?? null,
            $data['remoteJid'] ?? null,
            $data['remoteJID'] ?? null,
            $data['from'] ?? null,
            $data['sender'] ?? null,
            $data['jid'] ?? null,
            $data['chat'] ?? null,
            $data['phone'] ?? null,
            $payload['sender'] ?? null,
        ];
        $remoteJid = $this->selectSenderJid($jidCandidates);

        $fromMe = (bool) ($key['fromMe'] ?? $key['IsFromMe'] ?? $data['fromMe'] ?? $data['IsFromMe'] ?? $payload['fromMe'] ?? false);
        if ($fromMe) {
            $remoteJid = $this->selectOutgoingRecipientJid([
                $key['remoteJid'] ?? null, $key['remoteJID'] ?? null,
                $data['remoteJid'] ?? null, $data['remoteJID'] ?? null,
                $data['recipientAlt'] ?? null, $data['phone'] ?? null,
            ]);
        }
        $phone = $this->normalizePhone((string) ($remoteJid ?? ''));
        $isChannel = $this->containsJid($jidCandidates, fn (string $jid) => $this->isChannelJid($jid));
        $isBroadcast = $this->containsJid($jidCandidates, fn (string $jid) => $this->isBroadcastJid($jid));

        if ($phone === '' && ! $isChannel && ! $isBroadcast) {
            throw new InvalidArgumentException('Incoming message does not include a valid phone number.');
        }

        $text = $this->extractText($message, $data);
        $interactiveReply = $this->extractInteractiveReply($message, $data);
        $messageType = $this->detectMessageType($message, $data);
        $sharedContacts = $this->extractSharedContacts($message, $data);
        $replyContext = $this->extractReplyContext($message, $data);

        if ($messageType === 'contact' && blank($text)) {
            $text = $this->formatSharedContactsSummary($sharedContacts);
        }

        return [
            'event_name' => $this->extractEventName($payload, $data),
            'instance_key' => $payload['instance']
                ?? $payload['instanceKey']
                ?? $payload['instance_key']
                ?? $data['instance']
                ?? $data['instanceKey']
                ?? null,
            'instance_name' => $payload['instanceName']
                ?? $payload['instance_name']
                ?? $payload['name']
                ?? $data['instanceName']
                ?? $data['instance_name']
                ?? null,
            'external_message_id' => $key['id']
                ?? $key['ID']
                ?? $data['messageId']
                ?? $data['message_id']
                ?? $payload['messageId']
                ?? null,
            'reply_to_external_message_id' => $replyContext['external_message_id'],
            'reply_to_participant' => $replyContext['participant'],
            'reply_to_body' => $replyContext['body'],
            'phone' => $phone,
            'provider_jid' => $remoteJid,
            'name' => $data['pushName']
                ?? $data['PushName']
                ?? $data['senderName']
                ?? $payload['pushName']
                ?? null,
            'photo_url' => $data['profilePicUrl']
                ?? $data['profilePictureUrl']
                ?? $data['profile_picture_url']
                ?? $data['profile_picture']
                ?? $data['senderProfilePicUrl']
                ?? $payload['profilePicUrl']
                ?? $payload['profilePictureUrl']
                ?? $payload['profile_picture_url']
                ?? null,
            'body' => $text,
            'interactive_reply_id' => $interactiveReply['id'] ?? null,
            'interactive_reply_title' => $interactiveReply['title'] ?? null,
            'message_type' => $messageType,
            'shared_contacts' => $sharedContacts,
            'media_url' => $this->resolveInboundMediaReference(
                $data,
                $message,
                $this->mediaNodeForType($message, $messageType),
            ),
            'media_mime_type' => $data['mimetype']
                ?? $data['mimeType']
                ?? $data['media_mime_type']
                ?? $message['imageMessage']['mimetype']
                ?? $message['audioMessage']['mimetype']
                ?? $message['videoMessage']['mimetype']
                ?? $message['documentMessage']['mimetype']
                ?? null,
            'from_me' => (bool) ($key['fromMe'] ?? $key['IsFromMe'] ?? $data['fromMe'] ?? $data['IsFromMe'] ?? $payload['fromMe'] ?? false),
            'is_group' => $this->isGroupPayload($payload),
            'is_channel' => $isChannel,
            'is_broadcast' => $isBroadcast,
            'received_at' => now(),
            'payload' => $this->sanitizeInboundPayload($payload),
        ];
    }

    /** @return array<string, mixed> */
    private function parseNativeGoIncomingMessage(array $payload, array $data): array
    {
        $info = $data['Info'] ?? $data['info'] ?? [];
        $message = $data['Message'] ?? $data['message'] ?? [];
        $message = is_array($message) ? $message : [];
        $jidCandidates = [
            $info['SenderAlt'] ?? null,
            $info['senderAlt'] ?? null,
            $info['Sender'] ?? null,
            $info['sender'] ?? null,
            $info['Chat'] ?? null,
            $info['chat'] ?? null,
            $info['RecipientAlt'] ?? null,
            $info['recipientAlt'] ?? null,
            $data['jid'] ?? null,
            $data['chat'] ?? null,
            $data['phone'] ?? null,
        ];
        $fromMe = (bool) ($info['IsFromMe'] ?? $info['isFromMe'] ?? false);
        $sender = $fromMe
            ? $this->selectOutgoingRecipientJid([
                $info['Chat'] ?? null, $info['chat'] ?? null,
                $info['RecipientAlt'] ?? null, $info['recipientAlt'] ?? null,
                $data['chat'] ?? null, $data['phone'] ?? null,
            ])
            : $this->selectSenderJid($jidCandidates);
        $phone = $this->normalizePhone($sender);
        $isChannel = $this->containsJid($jidCandidates, fn (string $jid) => $this->isChannelJid($jid));
        $isBroadcast = $this->containsJid($jidCandidates, fn (string $jid) => $this->isBroadcastJid($jid));

        if ($phone === '' && ! $isChannel && ! $isBroadcast) {
            throw new InvalidArgumentException('Incoming message does not include a valid phone number.');
        }

        $mediaType = strtolower((string) ($info['MediaType'] ?? $info['mediaType'] ?? ''));
        $messageType = match ($mediaType) {
            'ptt', 'voice', 'voice_note', 'voicenote' => 'audio',
            'file' => 'document',
            default => $mediaType !== '' ? $mediaType : 'text',
        };
        $mediaNode = $messageType !== 'text' ? ($message[$messageType.'Message'] ?? []) : [];
        $mimeType = is_array($mediaNode) ? ($mediaNode['mimetype'] ?? null) : null;
        $mediaUrl = $this->resolveInboundMediaReference(
            $data,
            $message,
            is_array($mediaNode) ? $mediaNode : [],
        );
        $replyContext = $this->extractReplyContext($message, $data);

        return [
            'event_name' => $payload['event'] ?? null,
            'instance_key' => $payload['instanceId'] ?? $payload['instance'] ?? null,
            'instance_name' => $payload['instanceName'] ?? $payload['instance_name'] ?? null,
            'external_message_id' => $info['ID'] ?? $info['id'] ?? $data['messageId'] ?? null,
            'reply_to_external_message_id' => $replyContext['external_message_id'],
            'reply_to_participant' => $replyContext['participant'],
            'reply_to_body' => $replyContext['body'],
            'phone' => $phone,
            'provider_jid' => $sender,
            'name' => $info['PushName'] ?? $info['pushName'] ?? $data['pushName'] ?? null,
            'photo_url' => null,
            'body' => $message['conversation']
                ?? $message['extendedTextMessage']['text']
                ?? $data['buttonText']
                ?? (is_array($mediaNode) ? ($mediaNode['caption'] ?? null) : null),
            'interactive_reply_id' => filled($data['buttonId'] ?? null)
                ? mb_substr(trim((string) $data['buttonId']), 0, 256)
                : null,
            'interactive_reply_title' => filled($data['buttonText'] ?? null)
                ? mb_substr(trim((string) $data['buttonText']), 0, 250)
                : null,
            'message_type' => in_array($messageType, ['text', 'image', 'audio', 'video', 'document', 'sticker'], true) ? $messageType : 'unknown',
            'shared_contacts' => [],
            'media_url' => $mediaUrl,
            'media_mime_type' => $mimeType,
            'from_me' => (bool) ($info['IsFromMe'] ?? $info['isFromMe'] ?? false),
            'is_group' => $this->isGroupPayload($payload),
            'is_channel' => $isChannel,
            'is_broadcast' => $isBroadcast,
            'received_at' => isset($info['Timestamp']) || isset($info['timestamp'])
                ? Carbon::parse($info['Timestamp'] ?? $info['timestamp'])
                : now(),
            'payload' => $this->sanitizeInboundPayload($payload),
        ];
    }

    /** @return array<string, mixed> */
    private function mediaNodeForType(array $message, string $messageType): array
    {
        $node = match ($messageType) {
            'image' => $message['imageMessage'] ?? [],
            'audio' => $message['audioMessage'] ?? [],
            'video' => $message['videoMessage'] ?? [],
            'document' => $message['documentMessage'] ?? [],
            default => [],
        };

        return is_array($node) ? $node : [];
    }

    private function resolveInboundMediaReference(array ...$nodes): ?string
    {
        $references = [];

        foreach ($nodes as $node) {
            foreach (['mediaUrl', 'media_url', 'URL', 'url', 'directPath'] as $field) {
                $reference = $node[$field] ?? null;

                if (! is_string($reference)) {
                    continue;
                }

                $reference = trim($reference);
                if ($reference === '' || strlen($reference) > 4096 || str_starts_with(strtolower($reference), 'data:')) {
                    continue;
                }
                if (! str_starts_with(strtolower($reference), 'http://')
                    && ! str_starts_with(strtolower($reference), 'https://')
                    && ! str_starts_with($reference, '/')
                    && $this->looksLikeBase64Media($reference)) {
                    continue;
                }

                $references[] = $reference;
            }
        }

        return collect($references)->first(
            fn (string $reference): bool => str_starts_with(strtolower($reference), 'http://')
                || str_starts_with(strtolower($reference), 'https://')
        ) ?? ($references[0] ?? null);
    }

    private function looksLikeBase64Media(string $value): bool
    {
        if (strlen($value) < 64 || strlen($value) % 4 !== 0 || preg_match('/^[A-Za-z0-9+\/=]+$/', $value) !== 1) {
            return false;
        }

        return base64_decode($value, true) !== false;
    }

    /**
     * Return a persistence-safe copy while retaining provider message metadata
     * required by the native /message/downloadmedia endpoint.
     *
     * @return array<string, mixed>
     */
    private function sanitizeInboundPayload(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            $normalizedKey = str_replace(['_', '-'], '', strtolower((string) $key));

            if (in_array($normalizedKey, [
                'base64',
                'mediabase64',
                'filebase64',
                'apikey',
                'authorization',
                'token',
                'accesstoken',
            ], true)) {
                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeInboundPayload($value);

                continue;
            }

            if (is_string($value) && str_starts_with(strtolower(ltrim($value)), 'data:') && str_contains(strtolower($value), ';base64,')) {
                continue;
            }

            $sanitized[$key] = $value;
        }

        return $sanitized;
    }

    public function sendAttachment(
        WhatsappInstance $instance,
        string $phone,
        ConversationAttachment $attachment,
        ?string $caption = null,
        ?string $replyToExternalId = null,
        ?string $replyParticipant = null,
        ?string $replyBody = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        if (FiscalDocumentPolicy::isPrivateKeyFormat(strtolower(pathinfo($attachment->display_name, PATHINFO_EXTENSION)), (string) $attachment->mime_type)) {
            throw new InvalidArgumentException('Certificados com chave privada nao podem ser enviados como anexos comuns.');
        }
        $attachment->loadMissing('message');

        $settings = $instance->settings ?? [];
        $nativeGo = ($settings['driver'] ?? null) === 'evolution_go_native';
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $recipient = $this->resolveRecipient($instance, $phone, $nativeGo);
        $normalizedPhone = $this->normalizePhone($recipient['number']);
        $startedAt = microtime(true);

        if ($nativeGo) {
            $path = $settings['send_media_path'] ?? '/send/media';
            $endpoint = rtrim($instance->base_url, '/').$path;
            $payload = array_filter([
                'number' => $recipient['number'],
                'type' => $attachment->media_type,
                'caption' => $caption,
                'filename' => $attachment->display_name,
            ], fn ($value) => $value !== null && $value !== '');
            if (filled($replyToExternalId)) {
                $payload['quoted.messageId'] = $replyToExternalId;
                if (filled($replyParticipant)) {
                    $payload['quoted.participant'] = $replyParticipant;
                }
            }
        } elseif ($attachment->media_type === 'audio') {
            $path = $settings['send_audio_path'] ?? ($nativeGo ? '/send/audio' : '/message/sendWhatsAppAudio/{instance}');
            $endpoint = rtrim($instance->base_url, '/').($nativeGo ? $path : str_replace('{instance}', $instance->instance_key, $path));
            $payload = [
                'number' => $recipient['number'],
                'audio' => $this->encodeAttachmentAsBase64($attachment),
            ];

            if (! $recipient['format_jid']) {
                $payload['formatJid'] = false;
            }
            if (filled($replyToExternalId)) {
                $payload['quoted'] = $this->legacyQuotedPayload($replyToExternalId, $replyBody);
            }
        } else {
            $path = $settings['send_media_path'] ?? ($nativeGo ? '/send/media' : '/message/sendMedia/{instance}');
            $endpoint = rtrim($instance->base_url, '/').($nativeGo ? $path : str_replace('{instance}', $instance->instance_key, $path));
            $payload = array_filter([
                'number' => $recipient['number'],
                'mediatype' => $attachment->media_type,
                'mimetype' => $attachment->mime_type,
                'caption' => $caption,
                'media' => $this->encodeAttachmentAsBase64($attachment),
                'fileName' => $attachment->display_name,
            ], fn ($value) => $value !== null && $value !== '');

            if (! $recipient['format_jid']) {
                $payload['formatJid'] = false;
            }
            if (filled($replyToExternalId)) {
                $payload['quoted'] = $this->legacyQuotedPayload($replyToExternalId, $replyBody);
            }
        }

        try {
            $request = Http::withHeaders(array_filter([
                'apikey' => (string) $instance->api_key,
                'instanceId' => $nativeGo ? $instance->remote_instance_id : null,
            ]))
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds);

            if ($nativeGo) {
                $response = $request
                    ->attach('file', $this->attachmentBinary($attachment), $attachment->display_name, [
                        'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
                    ])
                    ->post($endpoint, $payload);
            } else {
                $response = $request->asJson()->post($endpoint, $payload);
            }
        } catch (Throwable $exception) {
            Log::warning('Evolution Go media request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'instance_key' => $instance->instance_key,
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeoutSeconds,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'phone_suffix' => substr($normalizedPhone, -4),
                'media_type' => $attachment->media_type,
                'attachment_id' => $attachment->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $responseBody = $response->json() ?? $response->body();

        if (! $response->successful()) {
            // Responses can echo credentials or media. Log only fixed safe fields.
            Log::warning('Evolution Go media provider rejected request.', [
                'organization_id' => $instance->organization_id,
                'whatsapp_instance_id' => $instance->id,
                'status' => $response->status(),
                'media_type' => $attachment->media_type,
                'mime_type' => $attachment->mime_type,
                'attachment_id' => $attachment->id,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            ]);
        }

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $this->extractExternalMessageId($responseBody),
            'endpoint' => $endpoint,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'timeout_seconds' => $timeoutSeconds,
        ];
    }

    public function fetchInboundMediaBinary(WhatsappInstance $instance, ConversationMessage $message): ?string
    {
        $settings = $instance->settings ?? [];
        $nativeGo = ($settings['driver'] ?? null) === 'evolution_go_native';
        $path = $settings['fetch_media_base64_path'] ?? ($nativeGo
            ? '/message/downloadmedia'
            : '/chat/getBase64FromMediaMessage/{instance}');
        $endpoint = rtrim($instance->base_url, '/').($nativeGo
            ? $path
            : str_replace('{instance}', $instance->instance_key, $path));
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));

        if ($nativeGo) {
            $rawMessage = data_get($message->payload, 'data.Message')
                ?? data_get($message->payload, 'data.message')
                ?? data_get($message->payload, 'Message')
                ?? data_get($message->payload, 'message');

            if (! is_array($rawMessage) || $rawMessage === []) {
                return null;
            }

            $payload = ['message' => $rawMessage];
        } else {
            $payload = ['message' => [
                'key' => [
                    'id' => $message->external_message_id,
                ],
            ], 'convertToMp4' => $message->message_type === 'video'];
        }

        try {
            $response = Http::withHeaders([
                'apikey' => $instance->api_key,
                'instanceId' => $nativeGo ? $instance->remote_instance_id : null,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->post($endpoint, $payload);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go media download request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'instance_key' => $instance->instance_key,
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeoutSeconds,
                'message_id' => $message->id,
                'external_message_id' => $message->external_message_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        return $this->decodeMediaBodyToBinary($response->body());
    }

    // The conversation JID is authoritative even when the provider reports IsGroup=false
    // or the normalized sender is the individual participant.
    public function isGroupPayload(array $payload): bool
    {
        $data = $payload['data'] ?? $payload;
        $data = is_array($data) ? $data : [];
        $info = $data['Info'] ?? $data['info'] ?? [];
        $info = is_array($info) ? $info : [];
        $message = $data['message'] ?? $data['Message'] ?? [];
        $message = is_array($message) ? $message : [];
        $key = $data['key'] ?? $message['key'] ?? [];
        $key = is_array($key) ? $key : [];

        foreach ([$data, $info, $key, $payload] as $node) {
            foreach (['isGroup', 'IsGroup'] as $flag) {
                if (filter_var($node[$flag] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    return true;
                }
            }
            foreach (['Chat', 'chat', 'remoteJid', 'remoteJID', 'jid', 'from', 'sender', 'Sender', 'participant'] as $field) {
                if (is_string($node[$field] ?? null) && str_ends_with(strtolower(trim($node[$field])), '@g.us')) {
                    return true;
                }
            }
        }

        return false;
    }

    public function shouldProcessIncomingMessage(array $messageData): bool
    {
        $eventName = strtolower((string) ($messageData['event_name'] ?? ''));

        if ($eventName !== '' && $this->isIgnoredEvent($eventName)) {
            return false;
        }

        if (blank($messageData['external_message_id'] ?? null)) {
            return false;
        }

        return filled($messageData['body'] ?? null)
            || filled($messageData['media_url'] ?? null)
            || ($messageData['message_type'] ?? 'unknown') !== 'unknown';
    }

    public function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/@.+$/', '', $phone) ?? '';

        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    /** @param array<int, mixed> $candidates */
    private function selectSenderJid(array $candidates): string
    {
        $jids = collect($candidates)
            ->filter(fn ($candidate) => is_string($candidate) && trim($candidate) !== '')
            ->map(fn (string $candidate) => preg_replace('/:\d+(?=@)/', '', trim($candidate)) ?? trim($candidate));

        return (string) ($jids->first(fn (string $jid) => preg_match('/@(s\.whatsapp\.net|c\.us)$/i', $jid) === 1)
            ?? $jids->first()
            ?? '');
    }

    /** @param array<int, mixed> $candidates */
    private function selectOutgoingRecipientJid(array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $jid = preg_replace('/:\d+(?=@)/', '', trim($candidate)) ?? '';
            if (preg_match('/^\+?\d{8,15}(@s\.whatsapp\.net|@c\.us)?$/iD', $jid)) {
                return $jid;
            }
        }

        return '';
    }

    private function isChannelJid(?string $jid): bool
    {
        return str_ends_with(strtolower(trim((string) $jid)), '@newsletter');
    }

    private function isBroadcastJid(?string $jid): bool
    {
        return str_ends_with(strtolower(trim((string) $jid)), '@broadcast');
    }

    /** @param array<int, mixed> $candidates */
    private function containsJid(array $candidates, callable $predicate): bool
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $predicate($candidate)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{number: string, format_jid: bool} */
    private function resolveRecipient(WhatsappInstance $instance, string $phone, bool $nativeGo): array
    {
        $normalizedPhone = $this->normalizePhone($phone);

        if (! $nativeGo) {
            return ['number' => $normalizedPhone, 'format_jid' => true];
        }

        $providerJid = str_contains($phone, '@') ? trim($phone) : null;

        if (! $providerJid && $normalizedPhone !== '') {
            $contact = Contact::query()
                ->where('organization_id', $instance->organization_id)
                ->where('phone', $normalizedPhone)
                ->first();
            $providerJid = filled($contact?->metadata['provider_jid'] ?? null)
                ? trim((string) $contact->metadata['provider_jid'])
                : null;
        }

        if ($providerJid && preg_match('/@(lid|s\.whatsapp\.net|c\.us)$/i', $providerJid) === 1) {
            return ['number' => $providerJid, 'format_jid' => false];
        }

        return ['number' => $normalizedPhone, 'format_jid' => true];
    }

    public function sendText(
        WhatsappInstance $instance,
        string $phone,
        string $body,
        ?string $replyToExternalId = null,
        ?string $replyParticipant = null,
        ?string $replyBody = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        $settings = $instance->settings ?? [];
        $nativeGo = ($settings['driver'] ?? null) === 'evolution_go_native';
        $path = $settings['send_text_path'] ?? ($nativeGo ? '/send/text' : '/message/sendText/{instance}');
        $endpoint = rtrim($instance->base_url, '/').($nativeGo ? $path : str_replace('{instance}', $instance->instance_key, $path));
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));

        $recipient = $this->resolveRecipient($instance, $phone, $nativeGo);
        $payload = [
            'number' => $recipient['number'],
            'text' => $body,
        ];

        if (! $recipient['format_jid']) {
            $payload['formatJid'] = false;
        }
        if (filled($replyToExternalId)) {
            $payload['quoted'] = $nativeGo
                ? array_filter([
                    'messageId' => $replyToExternalId,
                    'participant' => $replyParticipant,
                ], static fn (mixed $value): bool => filled($value))
                : $this->legacyQuotedPayload($replyToExternalId, $replyBody);
        }

        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders(array_filter([
                'apikey' => (string) $instance->api_key,
                'instanceId' => $nativeGo ? $instance->remote_instance_id : null,
                'Content-Type' => 'application/json',
            ]))
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->post($endpoint, $payload);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go sendText request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'instance_key' => $instance->instance_key,
                'endpoint' => $endpoint,
                'timeout_seconds' => $timeoutSeconds,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'phone_suffix' => substr($payload['number'], -4),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $responseBody = $response->json() ?? $response->body();
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $this->extractExternalMessageId($responseBody),
            'endpoint' => $endpoint,
            'elapsed_ms' => $elapsedMs,
            'timeout_seconds' => $timeoutSeconds,
        ];
    }

    /** @param array<int, array{id:string,title:string}> $options */
    public function sendQuickReplies(
        WhatsappInstance $instance,
        string $phone,
        string $body,
        array $options,
        ?string $replyToExternalId = null,
        ?string $replyParticipant = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        $buttons = collect($options)->take(3)->map(fn (array $option): array => [
            'type' => 'reply',
            'displayText' => mb_substr(trim((string) $option['title']), 0, 20),
            'id' => mb_substr(trim((string) $option['id']), 0, 256),
        ])->filter(fn (array $button): bool => $button['id'] !== '' && $button['displayText'] !== '')->values()->all();
        if ($buttons === []) {
            return $this->sendText($instance, $phone, $body, $replyToExternalId, $replyParticipant);
        }

        $settings = $instance->settings ?? [];
        $nativeGo = ($settings['driver'] ?? null) === 'evolution_go_native';
        $path = $settings['send_button_path'] ?? ($nativeGo ? '/send/button' : '/message/sendButtons/{instance}');
        $endpoint = rtrim($instance->base_url, '/').($nativeGo ? $path : str_replace('{instance}', $instance->instance_key, $path));
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $recipient = $this->resolveRecipient($instance, $phone, $nativeGo);
        $payload = [
            'number' => $recipient['number'],
            'description' => $body,
            'buttons' => $buttons,
        ];
        if (! $recipient['format_jid']) {
            $payload['formatJid'] = false;
        }
        if (filled($replyToExternalId)) {
            $payload['quoted'] = array_filter([
                'messageId' => $replyToExternalId,
                'participant' => $replyParticipant,
            ], static fn (mixed $value): bool => filled($value));
        }

        $startedAt = microtime(true);
        $response = Http::withHeaders(array_filter([
            'apikey' => (string) $instance->api_key,
            'instanceId' => $nativeGo ? $instance->remote_instance_id : null,
            'Content-Type' => 'application/json',
        ]))->acceptJson()->asJson()->connectTimeout(10)->timeout($timeoutSeconds)->post($endpoint, $payload);

        // A rejected interactive endpoint has no provider effect; preserve a
        // usable text fallback for older Evolution installations.
        if (in_array($response->status(), [400, 404, 405, 422], true)) {
            return $this->sendText($instance, $phone, $body, $replyToExternalId, $replyParticipant);
        }

        $responseBody = $response->json() ?? $response->body();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $this->extractExternalMessageId($responseBody),
            'endpoint' => $endpoint,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'timeout_seconds' => $timeoutSeconds,
        ];
    }

    private function testNativeGoConnection(WhatsappInstance $instance, int $timeoutSeconds): array
    {
        $endpoint = rtrim($instance->base_url, '/').'/instance/status';

        try {
            $response = Http::withHeaders(array_filter([
                'apikey' => (string) $instance->api_key,
                'instanceId' => $instance->remote_instance_id,
                'Content-Type' => 'application/json',
            ]))
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->get($endpoint);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go native instance status request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'remote_instance_id' => $instance->remote_instance_id,
                'endpoint' => $endpoint,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $body = $response->json() ?? $response->body();
        $loggedIn = data_get($body, 'data.loggedIn') ?? data_get($body, 'data.LoggedIn')
            ?? data_get($body, 'loggedIn') ?? data_get($body, 'LoggedIn');
        $transportConnected = data_get($body, 'data.connected') ?? data_get($body, 'data.Connected')
            ?? data_get($body, 'connected') ?? data_get($body, 'Connected');
        $hasConnectionState = $loggedIn !== null || $transportConnected !== null;
        $connected = $loggedIn === true && ($transportConnected === null || $transportConnected === true);

        return [
            'ok' => $response->successful() && $hasConnectionState,
            'status' => $response->status(),
            'body' => $body,
            'endpoint' => $endpoint,
            'instance_status' => $connected ? 'connected' : ($transportConnected === true ? 'awaiting_pairing' : 'disconnected'),
        ];
    }

    public function sanitizedErrorPayload(string $message, ?int $status = null, mixed $body = null): array
    {
        return array_filter([
            'message' => $message,
            'status' => $status,
            'body' => $body,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** @return array{external_message_id:?string,participant:?string,body:?string} */
    private function extractReplyContext(array $message, array $data): array
    {
        $mediaContext = null;
        foreach (['extendedTextMessage', 'imageMessage', 'audioMessage', 'videoMessage', 'documentMessage', 'stickerMessage'] as $node) {
            if (is_array($message[$node]['contextInfo'] ?? null)) {
                $mediaContext = $message[$node]['contextInfo'];
                break;
            }
        }

        $quoted = is_array($data['quoted'] ?? null) ? $data['quoted'] : [];
        $context = $mediaContext
            ?? (is_array($message['contextInfo'] ?? null) ? $message['contextInfo'] : null)
            ?? (is_array($data['contextInfo'] ?? null) ? $data['contextInfo'] : null)
            ?? [];
        $quotedMessage = $context['quotedMessage'] ?? $quoted['quotedMessage'] ?? [];
        $quotedMessage = is_array($quotedMessage) ? $quotedMessage : [];
        $externalId = $context['stanzaId']
            ?? $context['stanzaID']
            ?? $quoted['stanzaId']
            ?? $quoted['stanzaID']
            ?? $quoted['messageId']
            ?? null;

        return [
            'external_message_id' => is_string($externalId) && $externalId !== '' ? $externalId : null,
            'participant' => $context['participant'] ?? $quoted['participant'] ?? null,
            'body' => $quotedMessage !== [] ? $this->extractText($quotedMessage, []) : null,
        ];
    }

    private function extractText(array $message, array $data): ?string
    {
        return $message['conversation']
            ?? $message['extendedTextMessage']['text']
            ?? $message['imageMessage']['caption']
            ?? $message['videoMessage']['caption']
            ?? $message['documentMessage']['caption']
            ?? $data['text']
            ?? $data['body']
            ?? $data['messageText']
            ?? $data['buttonText']
            ?? $data['buttonId']
            ?? null;
    }

    /** @return array{id:string,title:string}|null */
    private function extractInteractiveReply(array $message, array $data): ?array
    {
        $id = $data['buttonId']
            ?? $data['selectedButtonId']
            ?? $message['buttonsResponseMessage']['selectedButtonId']
            ?? $message['listResponseMessage']['singleSelectReply']['selectedRowId']
            ?? null;
        if (! is_string($id) || trim($id) === '') {
            return null;
        }

        $title = $data['buttonText']
            ?? $data['selectedDisplayText']
            ?? $message['buttonsResponseMessage']['selectedDisplayText']
            ?? $message['listResponseMessage']['title']
            ?? '';

        return [
            'id' => mb_substr(trim($id), 0, 256),
            'title' => mb_substr(trim((string) $title), 0, 250),
        ];
    }

    /**
     * @return array<int, array{name:string,phone:string,vcard:?string}>
     */
    private function extractSharedContacts(array $message, array $data): array
    {
        $entries = [];

        if (isset($message['contactMessage']) && is_array($message['contactMessage'])) {
            $entries[] = $message['contactMessage'];
        }

        $arrayContacts = $message['contactsArrayMessage']['contacts'] ?? $message['contactsArrayMessage'] ?? $data['contacts'] ?? null;

        if (is_array($arrayContacts)) {
            foreach ($arrayContacts as $contactEntry) {
                if (is_array($contactEntry)) {
                    $entries[] = $contactEntry;
                }
            }
        }

        return collect($entries)
            ->map(function (array $entry): array {
                $vcard = $entry['vcard'] ?? $entry['Vcard'] ?? null;
                $phone = $this->extractPhoneFromVcard(is_string($vcard) ? $vcard : null)
                    ?: $this->normalizePhone((string) ($entry['phoneNumber'] ?? $entry['waid'] ?? ''));

                return [
                    'name' => trim((string) ($entry['displayName'] ?? $entry['fullName'] ?? $entry['name'] ?? 'Contato compartilhado')),
                    'phone' => $phone,
                    'vcard' => is_string($vcard) && $vcard !== '' ? $vcard : null,
                ];
            })
            ->filter(fn (array $contact) => $contact['name'] !== '' || $contact['phone'] !== '')
            ->unique(fn (array $contact) => $contact['name'].'|'.$contact['phone'])
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array{name:string,phone:string,vcard:?string}>  $sharedContacts
     */
    private function formatSharedContactsSummary(array $sharedContacts): ?string
    {
        if ($sharedContacts === []) {
            return 'Contato compartilhado pelo cliente.';
        }

        $lines = ['Contato compartilhado:'];

        foreach ($sharedContacts as $contact) {
            $label = trim((string) ($contact['name'] ?? 'Contato'));
            $phone = trim((string) ($contact['phone'] ?? ''));
            $lines[] = '- '.trim($label.($phone !== '' ? ' - '.$phone : ''));
        }

        return implode("\n", $lines);
    }

    private function extractPhoneFromVcard(?string $vcard): string
    {
        if (! $vcard) {
            return '';
        }

        if (! preg_match('/(?:TEL[^:]*:)(.+)/i', $vcard, $matches)) {
            return '';
        }

        return $this->normalizePhone(trim((string) ($matches[1] ?? '')));
    }

    private function detectMessageType(array $message, array $data): string
    {
        $explicitType = $data['messageType'] ?? $data['type'] ?? null;

        if (is_string($explicitType) && $explicitType !== '') {
            return match ($explicitType) {
                'conversation', 'extendedTextMessage', 'textMessage', 'native_flow_response', 'list_response', 'buttons_response', 'template_button_reply' => 'text',
                'imageMessage', 'image' => 'image',
                'audioMessage', 'audio' => 'audio',
                'videoMessage', 'video' => 'video',
                'documentMessage', 'document' => 'document',
                'stickerMessage', 'sticker' => 'sticker',
                'locationMessage', 'location' => 'location',
                'contactMessage', 'contactsArrayMessage', 'contact' => 'contact',
                default => 'unknown',
            };
        }

        return match (true) {
            isset($message['conversation']) || isset($message['extendedTextMessage']) => 'text',
            isset($message['imageMessage']) => 'image',
            isset($message['audioMessage']) => 'audio',
            isset($message['videoMessage']) => 'video',
            isset($message['documentMessage']) => 'document',
            isset($message['stickerMessage']) => 'sticker',
            isset($message['locationMessage']) => 'location',
            isset($message['contactMessage']) || isset($message['contactsArrayMessage']) => 'contact',
            default => 'unknown',
        };
    }

    private function extractEventName(array $payload, array $data): ?string
    {
        $eventName = $payload['event']
            ?? $payload['eventName']
            ?? $payload['event_name']
            ?? $data['event']
            ?? $data['eventName']
            ?? $data['event_name']
            ?? null;

        return is_string($eventName) && $eventName !== ''
            ? $eventName
            : null;
    }

    private function isIgnoredEvent(string $eventName): bool
    {
        foreach (
            [
                'messages.update',
                'message.update',
                'chats.update',
                'chat.update',
                'contacts.update',
                'contact.update',
                'presence.update',
                'connection.update',
                'groups.update',
                'group.update',
                'call.update',
                'calls.update',
            ] as $ignoredPrefix
        ) {
            if (str_starts_with($eventName, $ignoredPrefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function legacyQuotedPayload(string $externalMessageId, ?string $body): array
    {
        return [
            'key' => ['id' => $externalMessageId],
            'message' => ['conversation' => (string) $body],
        ];
    }

    private function extractExternalMessageId(mixed $responseBody): ?string
    {
        if (! is_array($responseBody)) {
            return null;
        }

        $candidates = [
            $responseBody['key']['id'] ?? null,
            $responseBody['message']['key']['id'] ?? null,
            $responseBody['data']['key']['id'] ?? null,
            $responseBody['data']['messageId'] ?? null,
            $responseBody['messageId'] ?? null,
            $responseBody['id'] ?? null,
            data_get($responseBody, 'data.Info.ID'),
            data_get($responseBody, 'Info.ID'),
            data_get($responseBody, 'data.info.id'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    private function normalizeInstanceStatusFromResponse(mixed $responseBody): string
    {
        if (! is_array($responseBody)) {
            return 'pending';
        }

        $status = strtolower((string) (
            $responseBody['instance']['state']
            ?? $responseBody['instance']['status']
            ?? $responseBody['state']
            ?? $responseBody['status']
            ?? $responseBody['connectionStatus']
            ?? ''
        ));

        return match (true) {
            in_array($status, ['open', 'connected', 'online'], true) => 'connected',
            in_array($status, ['close', 'closed', 'disconnected', 'offline'], true) => 'disconnected',
            in_array($status, ['error', 'failed'], true) => 'error',
            default => 'pending',
        };
    }

    private function findInstanceInListing(mixed $responseBody, string $instanceKey): ?array
    {
        if (! is_array($responseBody)) {
            return null;
        }

        $candidates = [];

        if (isset($responseBody[0]) && is_array($responseBody[0])) {
            $candidates = $responseBody;
        } elseif (isset($responseBody['instances']) && is_array($responseBody['instances'])) {
            $candidates = $responseBody['instances'];
        } elseif (isset($responseBody['data']) && is_array($responseBody['data'])) {
            $candidates = $responseBody['data'];
        }

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $candidateKey = (string) ($candidate['instanceName']
                ?? $candidate['instance']['instanceName']
                ?? $candidate['name']
                ?? $candidate['instance_key']
                ?? '');

            if ($candidateKey === $instanceKey) {
                return $candidate;
            }
        }

        return null;
    }

    private function encodeAttachmentAsBase64(ConversationAttachment $attachment): string
    {
        return base64_encode($this->attachmentBinary($attachment));
    }

    private function attachmentBinary(ConversationAttachment $attachment): string
    {
        if (! $this->attachmentStorage->exists($attachment)) {
            throw new InvalidArgumentException('Attachment file not found on configured storage.');
        }

        return $this->attachmentStorage->get($attachment);
    }

    private function decodeMediaBodyToBinary(string $body): ?string
    {
        $trimmed = trim($body);

        if ($trimmed === '') {
            return null;
        }

        $decodedJson = json_decode($trimmed, true);

        if (is_array($decodedJson)) {
            $candidates = [
                $decodedJson['base64'] ?? null,
                data_get($decodedJson, 'data.base64'),
                $decodedJson['data'] ?? null,
                $decodedJson['message'] ?? null,
            ];

            foreach ($candidates as $candidate) {
                if (is_string($candidate) && $candidate !== '') {
                    $binary = $this->decodeBase64String($candidate);

                    if ($binary !== null) {
                        return $binary;
                    }
                }
            }
        }

        return $this->decodeBase64String($trimmed);
    }

    private function decodeBase64String(string $value): ?string
    {
        $normalized = trim($value, "\"' \n\r\t");

        if (str_contains($normalized, ',')) {
            $parts = explode(',', $normalized, 2);
            $normalized = $parts[1] ?? $normalized;
        }

        $decoded = base64_decode($normalized, true);

        return is_string($decoded) && $decoded !== ''
            ? $decoded
            : null;
    }
}
