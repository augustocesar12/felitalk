<?php

namespace App\Services\WhatsApp;

use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Storage\AttachmentStorageService;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class WhatsAppCloudApiService
{
    public function __construct(private readonly AttachmentStorageService $attachmentStorage) {}

    public function testInstanceConnection(WhatsappInstance $instance): array
    {
        $phoneNumberId = $instance->cloudApiPhoneNumberId();
        $accessToken = $instance->cloudApiAccessToken();

        if ($phoneNumberId === null || $accessToken === null) {
            throw new InvalidArgumentException('Preencha access token e phone number ID da Cloud API.');
        }

        $endpoint = $this->graphEndpoint($instance, '/'.$phoneNumberId);

        try {
            $response = $this->request($instance)
                ->get($endpoint, [
                    'fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status',
                ]);
        } catch (Throwable $exception) {
            Log::warning('WhatsApp Cloud API instance test request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'phone_number_id' => $phoneNumberId,
                'endpoint' => $endpoint,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->recordAssetAccessFailure($instance, $response);
        $body = $response->json() ?? $response->body();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $body,
            'endpoint' => $endpoint,
            'instance_status' => $response->successful() ? 'connected' : 'error',
        ];
    }

    public function parseIncomingMessage(array $payload): array
    {
        $changeValue = $this->firstChangeValue($payload);
        $message = $changeValue['messages'][0] ?? null;

        if (! is_array($message)) {
            throw new InvalidArgumentException('Cloud API payload does not include a message.');
        }

        $phone = $this->normalizePhone((string) ($message['from'] ?? ''));

        if ($phone === '') {
            throw new InvalidArgumentException('Cloud API payload does not include a valid phone number.');
        }

        $type = (string) ($message['type'] ?? 'unknown');
        $mediaNode = is_array($message[$type] ?? null) ? $message[$type] : [];
        $messageType = $this->normalizeMessageType($type);
        $sharedContacts = $this->extractSharedContacts($message);
        $body = $this->extractText($message);
        $interactiveReply = $this->extractInteractiveReply($message);
        $replyContext = is_array($message['context'] ?? null) ? $message['context'] : [];

        if ($messageType === 'contact' && blank($body)) {
            $body = $this->formatSharedContactsSummary($sharedContacts);
        }

        return [
            'event_name' => 'messages',
            'instance_key' => null,
            'instance_name' => null,
            'phone_number_id' => (string) ($changeValue['metadata']['phone_number_id'] ?? ''),
            'external_message_id' => $message['id'] ?? null,
            'reply_to_external_message_id' => $replyContext['id'] ?? null,
            'reply_to_participant' => $replyContext['from'] ?? null,
            'reply_to_body' => null,
            'phone' => $phone,
            'name' => $changeValue['contacts'][0]['profile']['name'] ?? null,
            'photo_url' => null,
            'body' => $body,
            'interactive_reply_id' => $interactiveReply['id'] ?? null,
            'interactive_reply_title' => $interactiveReply['title'] ?? null,
            'message_type' => $messageType,
            'shared_contacts' => $sharedContacts,
            'media_url' => $mediaNode['id'] ?? null,
            'media_mime_type' => $mediaNode['mime_type'] ?? null,
            'from_me' => false,
            'is_group' => false,
            'received_at' => now(),
            'payload' => $payload,
        ];
    }

    public function shouldProcessIncomingMessage(array $messageData): bool
    {
        if (blank($messageData['external_message_id'] ?? null)) {
            return false;
        }

        return filled($messageData['body'] ?? null)
            || filled($messageData['media_url'] ?? null)
            || ($messageData['message_type'] ?? 'unknown') !== 'unknown';
    }

    public function normalizePhone(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    public function sendText(
        WhatsappInstance $instance,
        string $phone,
        string $body,
        ?string $replyToExternalId = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        $endpoint = $this->messagesEndpoint($instance);
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizePhone($phone),
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ];
        if (filled($replyToExternalId)) {
            $payload['context'] = ['message_id' => $replyToExternalId];
        }

        $startedAt = microtime(true);

        try {
            $response = $this->request($instance)->post($endpoint, $payload);
        } catch (Throwable $exception) {
            Log::warning('WhatsApp Cloud API sendText request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'phone_number_id' => $instance->cloudApiPhoneNumberId(),
                'endpoint' => $endpoint,
                'phone_suffix' => substr($payload['to'], -4),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->recordAssetAccessFailure($instance, $response);
        $responseBody = $response->json() ?? $response->body();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $responseBody['messages'][0]['id'] ?? null,
            'endpoint' => $endpoint,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'timeout_seconds' => $this->timeoutSeconds($instance),
        ];
    }

    /** @param array<int, array{id:string,title:string}> $options */
    public function sendQuickReplies(
        WhatsappInstance $instance,
        string $phone,
        string $body,
        array $options,
        ?string $replyToExternalId = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        $buttons = collect($options)->take(3)->map(fn (array $option): array => [
            'type' => 'reply',
            'reply' => [
                'id' => mb_substr(trim((string) $option['id']), 0, 256),
                'title' => mb_substr(trim((string) $option['title']), 0, 20),
            ],
        ])->filter(fn (array $button): bool => $button['reply']['id'] !== '' && $button['reply']['title'] !== '')->values()->all();
        if ($buttons === []) {
            return $this->sendText($instance, $phone, $body, $replyToExternalId);
        }

        $endpoint = $this->messagesEndpoint($instance);
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $this->normalizePhone($phone),
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => $buttons],
            ],
        ];
        if (filled($replyToExternalId)) {
            $payload['context'] = ['message_id' => $replyToExternalId];
        }

        $startedAt = microtime(true);
        $response = $this->request($instance)->post($endpoint, $payload);
        $responseBody = $response->json() ?? $response->body();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $responseBody['messages'][0]['id'] ?? null,
            'endpoint' => $endpoint,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'timeout_seconds' => $this->timeoutSeconds($instance),
        ];
    }

    public function sendAttachment(
        WhatsappInstance $instance,
        string $phone,
        ConversationAttachment $attachment,
        ?string $caption = null,
        ?string $replyToExternalId = null,
    ): array {
        $this->assertOutboundAllowed($instance);
        $extension = strtolower(pathinfo($attachment->display_name, PATHINFO_EXTENSION));
        if (FiscalDocumentPolicy::isPrivateKeyFormat($extension, (string) $attachment->mime_type)
            || isset(FiscalDocumentPolicy::EXTENDED[$extension])
            || FiscalDocumentPolicy::isXml((string) $attachment->mime_type)
            || FiscalDocumentPolicy::isJson((string) $attachment->mime_type)) {
            throw new InvalidArgumentException('Formato de documento nao suportado pela WhatsApp Cloud API.');
        }
        $mediaId = $this->uploadMedia($instance, $attachment);
        $endpoint = $this->messagesEndpoint($instance);
        $normalizedPhone = $this->normalizePhone($phone);
        $type = $this->normalizeAttachmentType($attachment->media_type);
        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $normalizedPhone,
            'type' => $type,
            $type => array_filter([
                'id' => $mediaId,
                'caption' => in_array($type, ['image', 'video', 'document'], true) ? $caption : null,
                'filename' => $type === 'document' ? $attachment->display_name : null,
            ], fn ($value) => $value !== null && $value !== ''),
        ];
        if (filled($replyToExternalId)) {
            $payload['context'] = ['message_id' => $replyToExternalId];
        }

        $startedAt = microtime(true);

        try {
            $response = $this->request($instance)->post($endpoint, $payload);
        } catch (Throwable $exception) {
            Log::warning('WhatsApp Cloud API media message request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'phone_number_id' => $instance->cloudApiPhoneNumberId(),
                'endpoint' => $endpoint,
                'phone_suffix' => substr($normalizedPhone, -4),
                'media_type' => $attachment->media_type,
                'attachment_id' => $attachment->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $this->recordAssetAccessFailure($instance, $response);
        $responseBody = $response->json() ?? $response->body();

        return [
            'ok' => $response->successful(),
            'status' => $response->status(),
            'body' => $responseBody,
            'external_message_id' => $responseBody['messages'][0]['id'] ?? null,
            'endpoint' => $endpoint,
            'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'timeout_seconds' => $this->timeoutSeconds($instance),
        ];
    }

    public function fetchInboundMediaBinary(WhatsappInstance $instance, ConversationMessage $message): ?string
    {
        $mediaId = $this->resolveInboundMediaId($message);

        if ($mediaId === '') {
            return null;
        }

        try {
            $metadataResponse = $this->request($instance)
                ->get($this->graphEndpoint($instance, '/'.$mediaId));
        } catch (Throwable $exception) {
            Log::warning('WhatsApp Cloud API media metadata request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'phone_number_id' => $instance->cloudApiPhoneNumberId(),
                'message_id' => $message->id,
                'media_id' => $mediaId,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if (! $metadataResponse->successful()) {
            return null;
        }

        $url = $metadataResponse->json('url');

        if (! is_string($url) || $url === '') {
            return null;
        }

        try {
            $binaryResponse = Http::withToken((string) $instance->cloudApiAccessToken())
                ->connectTimeout(10)
                ->timeout($this->timeoutSeconds($instance))
                ->get($url);
        } catch (Throwable $exception) {
            Log::warning('WhatsApp Cloud API media download request failed.', [
                'whatsapp_instance_id' => $instance->id,
                'phone_number_id' => $instance->cloudApiPhoneNumberId(),
                'message_id' => $message->id,
                'media_id' => $mediaId,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        return $binaryResponse->successful()
            ? $binaryResponse->body()
            : null;
    }

    public function sanitizedErrorPayload(string $message, ?int $status = null, mixed $body = null): array
    {
        return array_filter([
            'message' => $message,
            'status' => $status,
            'body' => $body,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function uploadMedia(WhatsappInstance $instance, ConversationAttachment $attachment): string
    {
        if (! $this->attachmentStorage->exists($attachment)) {
            throw new InvalidArgumentException('Attachment file not found on configured storage.');
        }

        $response = Http::withToken((string) $instance->cloudApiAccessToken())
            ->connectTimeout(10)
            ->timeout($this->timeoutSeconds($instance))
            ->attach('file', $this->attachmentStorage->get($attachment), $attachment->display_name)
            ->post($this->graphEndpoint($instance, '/'.$instance->cloudApiPhoneNumberId().'/media'), [
                'messaging_product' => 'whatsapp',
                'type' => $attachment->mime_type,
            ]);

        $this->recordAssetAccessFailure($instance, $response);
        if (! $response->successful()) {
            throw new InvalidArgumentException('WhatsApp Cloud API returned an error while uploading the attachment.');
        }

        $mediaId = $response->json('id');

        if (! is_string($mediaId) || $mediaId === '') {
            throw new InvalidArgumentException('WhatsApp Cloud API did not return a media id.');
        }

        return $mediaId;
    }

    /**
     * @return array<string, mixed>
     */
    private function firstChangeValue(array $payload): array
    {
        $value = $payload['entry'][0]['changes'][0]['value'] ?? [];

        return is_array($value) ? $value : [];
    }

    private function extractText(array $message): ?string
    {
        return $message['text']['body']
            ?? $message['image']['caption']
            ?? $message['video']['caption']
            ?? $message['document']['caption']
            ?? $message['button']['text']
            ?? $message['interactive']['button_reply']['title']
            ?? $message['interactive']['list_reply']['title']
            ?? $message['interactive']['nfm_reply']['body']
            ?? null;
    }

    /** @return array{id:string,title:string}|null */
    private function extractInteractiveReply(array $message): ?array
    {
        $reply = $message['interactive']['button_reply'] ?? $message['interactive']['list_reply'] ?? null;
        if (! is_array($reply) || blank($reply['id'] ?? null)) {
            return null;
        }

        return [
            'id' => mb_substr(trim((string) $reply['id']), 0, 256),
            'title' => mb_substr(trim((string) ($reply['title'] ?? '')), 0, 250),
        ];
    }

    /**
     * @return array<int, array{name:string,phone:string,vcard:?string}>
     */
    private function extractSharedContacts(array $message): array
    {
        $contacts = $message['contacts'] ?? [];

        if (! is_array($contacts)) {
            return [];
        }

        return collect($contacts)
            ->map(function (array $contact): array {
                $phones = is_array($contact['phones'] ?? null) ? $contact['phones'] : [];
                $firstPhone = $phones[0] ?? [];
                $phone = $this->normalizePhone((string) ($firstPhone['phone'] ?? $firstPhone['wa_id'] ?? ''));
                $nameParts = is_array($contact['name'] ?? null) ? $contact['name'] : [];
                $formattedName = trim((string) (
                    $nameParts['formatted_name']
                    ?? implode(' ', array_filter([
                        $nameParts['first_name'] ?? null,
                        $nameParts['last_name'] ?? null,
                    ]))
                    ?: 'Contato compartilhado'
                ));

                return [
                    'name' => $formattedName,
                    'phone' => $phone,
                    'vcard' => null,
                ];
            })
            ->filter(fn (array $contact) => $contact['name'] !== '' || $contact['phone'] !== '')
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

    private function normalizeMessageType(string $type): string
    {
        return match ($type) {
            'text', 'button', 'interactive' => 'text',
            'image' => 'image',
            'audio', 'voice' => 'audio',
            'video' => 'video',
            'document' => 'document',
            'contacts' => 'contact',
            'sticker' => 'sticker',
            'location' => 'location',
            default => 'unknown',
        };
    }

    private function normalizeAttachmentType(string $mediaType): string
    {
        return match ($mediaType) {
            'image' => 'image',
            'audio' => 'audio',
            'video' => 'video',
            default => 'document',
        };
    }

    private function resolveInboundMediaId(ConversationMessage $message): string
    {
        $payload = $message->payload ?? [];
        $value = $payload['entry'][0]['changes'][0]['value'] ?? [];
        $mediaType = $message->message_type;
        $messageNode = $value['messages'][0][$this->webhookNodeForMessageType($mediaType)] ?? [];

        if (is_array($messageNode) && is_string($messageNode['id'] ?? null) && $messageNode['id'] !== '') {
            return $messageNode['id'];
        }

        return is_string($message->media_url) ? $message->media_url : '';
    }

    private function webhookNodeForMessageType(string $messageType): string
    {
        return match ($messageType) {
            'image' => 'image',
            'audio' => 'audio',
            'video' => 'video',
            'document' => 'document',
            default => 'document',
        };
    }

    private function recordAssetAccessFailure(WhatsappInstance $instance, Response $response): void
    {
        // Only a definitive refusal of this phone resource, not a timeout, recipient
        // error or missing media object, invalidates the observed channel health.
        if (! in_array($response->status(), [400, 401, 403], true)
            || (int) $response->json('error.code') !== 100
            || (int) $response->json('error.error_subcode') !== 33) {
            return;
        }
        $observedSettings = $instance->settings ?? [];
        DB::transaction(function () use ($instance, $observedSettings) {
            $current = WhatsappInstance::query()->where('organization_id', $instance->organization_id)
                ->where('provider', 'whatsapp_cloud_api')->whereKey($instance->id)->lockForUpdate()->first();
            if (! $current?->is_active
                || $current->cloudApiPhoneNumberId() !== $instance->cloudApiPhoneNumberId()
                || ($current->settings['cloud_api_access_token'] ?? null) !== ($observedSettings['cloud_api_access_token'] ?? null)) {
                return; // An old response must not invalidate newer consent or reactivate a removed channel.
            }
            $current->forceFill(['status' => 'error', 'provisioning_error' => 'meta_asset_access_denied'])->save();
            $instance->setRawAttributes($current->getAttributes(), true);
        });
    }

    private function request(WhatsappInstance $instance)
    {
        $accessToken = $instance->cloudApiAccessToken();

        if ($accessToken === null) {
            throw new InvalidArgumentException('WhatsApp Cloud API access token not configured.');
        }

        return Http::withToken($accessToken)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout($this->timeoutSeconds($instance));
    }

    private function assertOutboundAllowed(WhatsappInstance $instance): void
    {
        if (! app(MessagingAccessPolicy::class)->allows($instance, true)) {
            throw new \RuntimeException('WhatsApp outbound operation is not authorized.');
        }
    }

    private function messagesEndpoint(WhatsappInstance $instance): string
    {
        $phoneNumberId = $instance->cloudApiPhoneNumberId();

        if ($phoneNumberId === null) {
            throw new InvalidArgumentException('WhatsApp Cloud API phone number ID not configured.');
        }

        return $this->graphEndpoint($instance, '/'.$phoneNumberId.'/messages');
    }

    private function graphEndpoint(WhatsappInstance $instance, string $path): string
    {
        $baseUrl = rtrim((string) ($instance->base_url ?: config('services.whatsapp_cloud_api.base_url', 'https://graph.facebook.com')), '/');
        $version = trim((string) ($instance->cloudApiVersion() ?? config('services.whatsapp_cloud_api.version', 'v23.0')), '/');

        return $baseUrl.'/'.$version.$path;
    }

    private function timeoutSeconds(WhatsappInstance $instance): int
    {
        $settings = $instance->settings ?? [];

        return min(120, max(5, (int) ($settings['send_timeout_seconds'] ?? AutomationSettingsService::DEFAULT_SEND_TIMEOUT_SECONDS)));
    }
}
