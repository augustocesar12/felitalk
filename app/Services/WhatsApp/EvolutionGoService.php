<?php

namespace App\Services\WhatsApp;

use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class EvolutionGoService
{
    public function testInstanceConnection(WhatsappInstance $instance): array
    {
        $settings = $instance->settings ?? [];
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $connectionStatePath = $settings['instance_test_path'] ?? '/instance/connectionState/{instance}';
        $connectionStateEndpoint = rtrim($instance->base_url, '/') . str_replace('{instance}', $instance->instance_key, $connectionStatePath);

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
        $fallbackEndpoint = rtrim($instance->base_url, '/') . $fallbackPath;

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
        $message = $data['message'] ?? [];
        $key = $data['key'] ?? $message['key'] ?? [];

        $remoteJid = $key['remoteJid']
            ?? $data['remoteJid']
            ?? $data['from']
            ?? $data['sender']
            ?? $payload['sender']
            ?? null;

        $phone = $this->normalizePhone((string) ($remoteJid ?? ''));

        if ($phone === '') {
            throw new InvalidArgumentException('Incoming message does not include a valid phone number.');
        }

        $text = $this->extractText($message, $data);
        $messageType = $this->detectMessageType($message, $data);
        $sharedContacts = $this->extractSharedContacts($message, $data);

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
                ?? $data['messageId']
                ?? $data['message_id']
                ?? $payload['messageId']
                ?? null,
            'phone' => $phone,
            'name' => $data['pushName']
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
            'message_type' => $messageType,
            'shared_contacts' => $sharedContacts,
            'media_url' => $data['mediaUrl']
                ?? $data['media_url']
                ?? $message['imageMessage']['url']
                ?? $message['audioMessage']['url']
                ?? $message['videoMessage']['url']
                ?? $message['documentMessage']['url']
                ?? null,
            'media_mime_type' => $data['mimetype']
                ?? $data['mimeType']
                ?? $data['media_mime_type']
                ?? $message['imageMessage']['mimetype']
                ?? $message['audioMessage']['mimetype']
                ?? $message['videoMessage']['mimetype']
                ?? $message['documentMessage']['mimetype']
                ?? null,
            'from_me' => (bool) ($key['fromMe'] ?? $data['fromMe'] ?? $payload['fromMe'] ?? false),
            'is_group' => str_contains((string) ($remoteJid ?? ''), '@g.us'),
            'received_at' => now(),
            'payload' => $payload,
        ];
    }

    public function sendAttachment(
        WhatsappInstance $instance,
        string $phone,
        ConversationAttachment $attachment,
        ?string $caption = null
    ): array {
        $attachment->loadMissing('message');

        $settings = $instance->settings ?? [];
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
        $normalizedPhone = $this->normalizePhone($phone);
        $base64Content = $this->encodeAttachmentAsBase64($attachment);
        $startedAt = microtime(true);

        if ($attachment->media_type === 'audio') {
            $path = $settings['send_audio_path'] ?? '/message/sendWhatsAppAudio/{instance}';
            $endpoint = rtrim($instance->base_url, '/') . str_replace('{instance}', $instance->instance_key, $path);
            $payload = [
                'number' => $normalizedPhone,
                'audio' => $base64Content,
            ];
        } else {
            $path = $settings['send_media_path'] ?? '/message/sendMedia/{instance}';
            $endpoint = rtrim($instance->base_url, '/') . str_replace('{instance}', $instance->instance_key, $path);
            $payload = array_filter([
                'number' => $normalizedPhone,
                'mediatype' => $attachment->media_type,
                'mimetype' => $attachment->mime_type,
                'caption' => $caption,
                'media' => $base64Content,
                'fileName' => $attachment->display_name,
            ], fn ($value) => $value !== null && $value !== '');
        }

        try {
            $response = Http::withHeaders([
                'apikey' => $instance->api_key,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->post($endpoint, $payload);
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
        $path = $settings['fetch_media_base64_path'] ?? '/chat/getBase64FromMediaMessage/{instance}';
        $endpoint = rtrim($instance->base_url, '/') . str_replace('{instance}', $instance->instance_key, $path);
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));

        $payload = [
            'message' => [
                'key' => [
                    'id' => $message->external_message_id,
                ],
            ],
            'convertToMp4' => $message->message_type === 'video',
        ];

        try {
            $response = Http::withHeaders([
                'apikey' => $instance->api_key,
                'Content-Type' => 'application/json',
            ])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout($timeoutSeconds)
                ->post($endpoint, $payload);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go getBase64FromMediaMessage request failed.', [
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

    public function sendText(WhatsappInstance $instance, string $phone, string $body): array
    {
        $settings = $instance->settings ?? [];
        $path = $settings['send_text_path'] ?? '/message/sendText/{instance}';
        $endpoint = rtrim($instance->base_url, '/') . str_replace('{instance}', $instance->instance_key, $path);
        $timeoutSeconds = min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));

        $payload = [
            'number' => $this->normalizePhone($phone),
            'text' => $body,
        ];

        $startedAt = microtime(true);

        try {
            $response = Http::withHeaders([
                'apikey' => $instance->api_key,
                'Content-Type' => 'application/json',
            ])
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

    public function sanitizedErrorPayload(string $message, ?int $status = null, mixed $body = null): array
    {
        return array_filter([
            'message' => $message,
            'status' => $status,
            'body' => $body,
        ], fn ($value) => $value !== null && $value !== '');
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
            ?? null;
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
            ->unique(fn (array $contact) => $contact['name'] . '|' . $contact['phone'])
            ->values()
            ->all();
    }

    /**
     * @param array<int, array{name:string,phone:string,vcard:?string}> $sharedContacts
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
            $lines[] = '- ' . trim($label . ($phone !== '' ? ' - ' . $phone : ''));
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
                'conversation', 'extendedTextMessage', 'textMessage' => 'text',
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
        foreach ([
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
        ] as $ignoredPrefix) {
            if (str_starts_with($eventName, $ignoredPrefix)) {
                return true;
            }
        }

        return false;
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
        $disk = Storage::disk($attachment->storage_disk);

        if (! $disk->exists($attachment->storage_path)) {
            throw new InvalidArgumentException('Attachment file not found on configured storage.');
        }

        $contents = $disk->get($attachment->storage_path);

        return base64_encode($contents);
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
