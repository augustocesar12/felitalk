<?php

namespace App\Services\WhatsApp;

use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationAudioTranscriptionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ConversationAttachmentService
{
    public const STORAGE_DISK = 'local';

    /**
     * @var array<string, array{label:string, extensions:array<int, string>, mime_prefixes:array<int, string>, max_bytes:int, default_extension:string}>
     */
    private const DEFINITIONS = [
        'image' => [
            'label' => 'imagem',
            'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'mime_prefixes' => ['image/jpeg', 'image/png', 'image/webp'],
            'max_bytes' => 10 * 1024 * 1024,
            'default_extension' => 'jpg',
        ],
        'document' => [
            'label' => 'documento',
            'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx'],
            'mime_prefixes' => [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
            'max_bytes' => 20 * 1024 * 1024,
            'default_extension' => 'pdf',
        ],
        'audio' => [
            'label' => 'audio',
            'extensions' => ['mp3', 'ogg', 'm4a'],
            'mime_prefixes' => ['audio/mpeg', 'audio/ogg', 'audio/mp4', 'audio/x-m4a'],
            'max_bytes' => 20 * 1024 * 1024,
            'default_extension' => 'mp3',
        ],
        'video' => [
            'label' => 'video',
            'extensions' => ['mp4', 'webm'],
            'mime_prefixes' => ['video/mp4', 'video/webm'],
            'max_bytes' => 30 * 1024 * 1024,
            'default_extension' => 'mp4',
        ],
    ];

    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly ConversationAttachmentOcrService $ocrService,
        private readonly ConversationAudioTranscriptionService $transcriptionService,
    ) {}

    public function inputAcceptAttribute(): string
    {
        return implode(',', [
            '.jpg', '.jpeg', '.png', '.webp',
            '.pdf', '.doc', '.docx', '.xls', '.xlsx',
            '.mp3', '.ogg', '.m4a',
            '.mp4', '.webm',
        ]);
    }

    public function rulesSummary(): string
    {
        return 'Imagens: jpg, jpeg, png, webp ate 10 MB. Documentos: pdf, doc, docx, xls, xlsx ate 20 MB. Audios: mp3, ogg, m4a ate 20 MB. Videos: mp4, webm ate 30 MB.';
    }

    /**
     * @return array{media_type:string,mime_type:string,file_size:int,display_name:string,original_name:?string,stored_name:string,storage_path:string,storage_disk:string,metadata:array<string,mixed>}
     */
    public function storeUploadedAttachment(Conversation $conversation, ConversationMessage $message, UploadedFile $file): array
    {
        $mediaType = $this->detectMediaType(
            strtolower((string) $file->getClientOriginalExtension()),
            strtolower((string) $file->getMimeType())
        );

        if (! $mediaType) {
            throw ValidationException::withMessages([
                'attachment' => ['Tipo de anexo nao suportado.'],
            ]);
        }

        $originalName = $file->getClientOriginalName() ?: null;
        $mimeType = strtolower((string) ($file->getMimeType() ?: 'application/octet-stream'));
        $fileSize = (int) $file->getSize();
        $this->assertSupportedSize($mediaType, $fileSize);

        $displayName = $this->friendlyDisplayName($originalName, $mediaType, $mimeType);
        $stored = $this->buildStoredPath(
            $conversation->organization_id,
            $conversation->id,
            $message->id,
            $displayName,
            $mimeType,
            $this->hashFromFile($file),
            now()->format('Y/m')
        );

        Storage::disk(self::STORAGE_DISK)->putFileAs(
            dirname($stored['storage_path']),
            $file,
            $stored['stored_name']
        );

        return [
            'media_type' => $mediaType,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'display_name' => $displayName,
            'original_name' => $originalName,
            'stored_name' => $stored['stored_name'],
            'storage_path' => $stored['storage_path'],
            'storage_disk' => self::STORAGE_DISK,
            'metadata' => [
                'source' => 'panel_upload',
                'client_extension' => strtolower((string) $file->getClientOriginalExtension()),
            ],
        ];
    }

    public function createAttachmentRecord(ConversationMessage $message, array $attributes): ConversationAttachment
    {
        return ConversationAttachment::query()->create([
            'organization_id' => $message->organization_id,
            'conversation_id' => $message->conversation_id,
            'conversation_message_id' => $message->id,
            'department_id' => $message->department_id,
            'whatsapp_instance_id' => $message->whatsapp_instance_id,
            'direction' => $message->direction,
            'media_type' => $attributes['media_type'],
            'mime_type' => $attributes['mime_type'],
            'file_size' => $attributes['file_size'],
            'storage_disk' => $attributes['storage_disk'] ?? self::STORAGE_DISK,
            'storage_path' => $attributes['storage_path'],
            'stored_name' => $attributes['stored_name'],
            'display_name' => $attributes['display_name'],
            'original_name' => $attributes['original_name'] ?? null,
            'metadata' => $attributes['metadata'] ?? null,
        ]);
    }

    public function captureInboundAttachment(ConversationMessage $message): ?ConversationAttachment
    {
        if (! in_array($message->message_type, array_keys(self::DEFINITIONS), true)) {
            return null;
        }

        $existing = $message->attachments()->first();

        if ($existing) {
            $this->queueOcrIfEligible($existing);
            $this->queueTranscriptionIfEligible($existing);

            return $existing;
        }

        $metadata = $this->extractInboundMetadata($message);
        $mediaUrl = $metadata['provider_url'] ?? $message->media_url;

        if (! is_string($mediaUrl) || $mediaUrl === '') {
            return null;
        }

        $binary = $this->fetchInboundAttachmentBinary($message, $mediaUrl);
        $fileSize = $this->normalizeInboundFileSize($metadata['file_size'] ?? null) ?: strlen($binary);
        $mimeType = strtolower((string) ($metadata['mime_type'] ?? $message->media_mime_type ?? 'application/octet-stream'));
        $mediaType = $this->detectMediaTypeFromMessage($message->message_type, $mimeType);

        if (! $mediaType) {
            throw new RuntimeException('O tipo do anexo recebido nao e suportado.');
        }

        $this->assertSupportedSize($mediaType, $fileSize);

        $displayName = $this->friendlyDisplayName($metadata['original_name'] ?? null, $mediaType, $mimeType);
        $stored = $this->buildStoredPath(
            $message->organization_id,
            $message->conversation_id,
            $message->id,
            $displayName,
            $mimeType,
            sha1($binary),
            now()->format('Y/m')
        );

        Storage::disk(self::STORAGE_DISK)->put($stored['storage_path'], $binary);

        $attachment = $this->createAttachmentRecord($message, [
            'media_type' => $mediaType,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'display_name' => $displayName,
            'original_name' => $metadata['original_name'] ?? null,
            'stored_name' => $stored['stored_name'],
            'storage_path' => $stored['storage_path'],
            'storage_disk' => self::STORAGE_DISK,
            'metadata' => [
                'source' => 'webhook_download',
                'provider_url' => $mediaUrl,
                'caption' => $metadata['caption'] ?? null,
            ],
        ]);

        $this->queueOcrIfEligible($attachment);
        $this->queueTranscriptionIfEligible($attachment);

        return $attachment;
    }

    public function ensureDecryptedContent(ConversationAttachment $attachment): ConversationAttachment
    {
        $attachment->loadMissing('message.whatsappInstance');
        $disk = Storage::disk($attachment->storage_disk);

        if (! $disk->exists($attachment->storage_path)) {
            return $attachment;
        }

        $content = $disk->get($attachment->storage_path);

        if ($this->contentMatchesMime($content, $attachment->mime_type)) {
            return $attachment;
        }

        $message = $attachment->message;
        $instance = $message?->whatsappInstance;

        if (! $message || ! $instance) {
            return $attachment;
        }

        $providerUrl = $attachment->metadata['provider_url'] ?? $message->media_url;

        if (! is_string($providerUrl) || $providerUrl === '') {
            return $attachment;
        }

        $binary = $this->fetchInboundAttachmentBinary($message, $providerUrl);

        if (! $this->contentMatchesMime($binary, $attachment->mime_type)) {
            return $attachment;
        }

        $disk->put($attachment->storage_path, $binary);

        $attachment->forceFill([
            'file_size' => strlen($binary),
            'metadata' => array_merge($attachment->metadata ?? [], [
                'recovered_at' => now()->toISOString(),
                'recovered_via' => 'evolution_base64',
            ]),
        ])->save();

        return $attachment->refresh();
    }

    public function canUserViewAttachment(?User $user, ConversationAttachment $attachment, DepartmentHierarchyService $hierarchyService): bool
    {
        $visibleDepartmentIds = $hierarchyService->visibleDepartmentIdsForUser($user, $attachment->organization_id);

        return in_array($attachment->department_id, $visibleDepartmentIds, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function extractInboundMetadata(ConversationMessage $message): array
    {
        $payload = $message->payload ?? [];
        $data = $payload['data'] ?? $payload;
        $innerMessage = $data['message'] ?? [];

        $messageNode = match ($message->message_type) {
            'image' => $innerMessage['imageMessage'] ?? [],
            'audio' => $innerMessage['audioMessage'] ?? [],
            'video' => $innerMessage['videoMessage'] ?? [],
            'document' => $innerMessage['documentMessage'] ?? [],
            default => [],
        };

        return [
            'provider_url' => $data['mediaUrl']
                ?? $data['media_url']
                ?? $messageNode['url']
                ?? $messageNode['directPath']
                ?? null,
            'mime_type' => $data['mimetype']
                ?? $data['mimeType']
                ?? $messageNode['mimetype']
                ?? $messageNode['mimeType']
                ?? null,
            'original_name' => $data['fileName']
                ?? $data['file_name']
                ?? $messageNode['fileName']
                ?? $messageNode['title']
                ?? null,
            'file_size' => $data['fileLength']
                ?? $data['file_size']
                ?? $messageNode['fileLength']
                ?? $messageNode['fileSize']
                ?? null,
            'caption' => $messageNode['caption'] ?? null,
        ];
    }

    public function resolveAttachmentOrFail(ConversationMessage $message): ConversationAttachment
    {
        $attachment = $message->attachments()->first();

        if (! $attachment) {
            throw new RuntimeException('A mensagem nao possui anexo associado.');
        }

        return $attachment;
    }

    private function detectMediaType(string $extension, string $mimeType): ?string
    {
        foreach (self::DEFINITIONS as $mediaType => $definition) {
            if (in_array($extension, $definition['extensions'], true)) {
                return $mediaType;
            }

            foreach ($definition['mime_prefixes'] as $allowedMime) {
                if ($mimeType === $allowedMime || str_starts_with($mimeType, $allowedMime.';')) {
                    return $mediaType;
                }
            }
        }

        return null;
    }

    private function detectMediaTypeFromMessage(string $messageType, string $mimeType): ?string
    {
        if (isset(self::DEFINITIONS[$messageType])) {
            return $messageType;
        }

        return $this->detectMediaType('', $mimeType);
    }

    private function assertSupportedSize(string $mediaType, int $fileSize): void
    {
        $definition = self::DEFINITIONS[$mediaType] ?? null;

        if (! $definition) {
            throw ValidationException::withMessages([
                'attachment' => ['Tipo de anexo nao suportado.'],
            ]);
        }

        if ($fileSize > $definition['max_bytes']) {
            throw ValidationException::withMessages([
                'attachment' => [
                    sprintf(
                        'O arquivo excede o limite para %s (%s).',
                        $definition['label'],
                        $this->formatBytes($definition['max_bytes'])
                    ),
                ],
            ]);
        }
    }

    /**
     * @return array{stored_name:string,storage_path:string}
     */
    private function buildStoredPath(
        int $organizationId,
        int $conversationId,
        int $messageId,
        string $displayName,
        string $mimeType,
        string $hash,
        string $datePath
    ): array {
        $extension = $this->extensionFromNameOrMime($displayName, $mimeType);
        $baseName = pathinfo($displayName, PATHINFO_FILENAME);
        $slug = Str::slug($baseName);

        if ($slug === '') {
            $slug = 'arquivo';
        }

        $storedName = sprintf('%s-%s.%s', $slug, substr($hash, 0, 16), $extension);
        $storagePath = sprintf(
            'whatsapp-attachments/org-%d/conversation-%d/message-%d/%s/%s',
            $organizationId,
            $conversationId,
            $messageId,
            $datePath,
            $storedName
        );

        return [
            'stored_name' => $storedName,
            'storage_path' => $storagePath,
        ];
    }

    private function hashFromFile(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();

        if (is_string($realPath) && $realPath !== '' && is_file($realPath)) {
            return sha1_file($realPath) ?: sha1(Str::uuid()->toString());
        }

        return sha1(Str::uuid()->toString());
    }

    private function friendlyDisplayName(?string $originalName, string $mediaType, string $mimeType): string
    {
        $defaultBaseName = self::DEFINITIONS[$mediaType]['label'] ?? 'arquivo';
        $sanitizedOriginal = trim((string) $originalName);

        $baseName = pathinfo($sanitizedOriginal, PATHINFO_FILENAME);
        $extension = pathinfo($sanitizedOriginal, PATHINFO_EXTENSION);

        $baseName = preg_replace('/[^\pL\pN\-\._ ]+/u', '', $baseName) ?? '';
        $baseName = preg_replace('/\s+/', ' ', trim($baseName)) ?? '';

        if ($baseName === '') {
            $baseName = ucfirst($defaultBaseName).' '.now()->format('Ymd-His');
        }

        $resolvedExtension = strtolower($extension !== ''
            ? $extension
            : $this->extensionFromNameOrMime($sanitizedOriginal, $mimeType));

        return $resolvedExtension !== ''
            ? sprintf('%s.%s', $baseName, $resolvedExtension)
            : $baseName;
    }

    private function extensionFromNameOrMime(string $name, string $mimeType): string
    {
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        if ($extension !== '') {
            return $extension;
        }

        foreach (self::DEFINITIONS as $definition) {
            foreach ($definition['mime_prefixes'] as $allowedMime) {
                if ($mimeType === $allowedMime || str_starts_with($mimeType, $allowedMime.';')) {
                    return $definition['default_extension'];
                }
            }
        }

        return 'bin';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return (string) (int) round($bytes / 1024 / 1024).' MB';
        }

        if ($bytes >= 1024) {
            return (string) (int) round($bytes / 1024).' KB';
        }

        return $bytes.' B';
    }

    private function fetchInboundAttachmentBinary(ConversationMessage $message, string $mediaUrl): string
    {
        if (preg_match('/^data:[^;]+;base64,(.+)$/s', $mediaUrl, $matches) === 1) {
            $binary = base64_decode($matches[1], true);

            if (is_string($binary) && $binary !== '') {
                return $binary;
            }

            throw new RuntimeException('O anexo recebido possui conteúdo base64 inválido.');
        }

        $message->loadMissing('whatsappInstance');

        $instance = $message->whatsappInstance;

        if ($instance && filled($message->external_message_id)) {
            $binary = $instance->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->fetchInboundMediaBinary($instance, $message)
                : $this->evolutionGoService->fetchInboundMediaBinary($instance, $message);

            if (is_string($binary) && $binary !== '') {
                return $binary;
            }
        }

        $response = Http::connectTimeout(10)
            ->timeout(60)
            ->get($mediaUrl);

        if (! $response->successful()) {
            throw new RuntimeException('Não foi possível baixar o anexo recebido da Evolution.');
        }

        return $response->body();
    }

    private function normalizeInboundFileSize(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        if (is_array($value)) {
            if (isset($value['low']) && is_numeric($value['low'])) {
                $low = (int) $value['low'];
                $high = isset($value['high']) && is_numeric($value['high'])
                    ? (int) $value['high']
                    : 0;

                return $low + ($high * 4294967296);
            }

            if (isset($value['unsigned']) && is_numeric($value['unsigned']) && (int) $value['unsigned'] > 1) {
                return (int) $value['unsigned'];
            }
        }

        return null;
    }

    private function contentMatchesMime(string $content, string $mimeType): bool
    {
        $prefix = substr($content, 0, 16);
        $mimeType = strtolower($mimeType);

        return match (true) {
            $mimeType === 'application/pdf' => str_starts_with($prefix, '%PDF'),
            str_starts_with($mimeType, 'image/png') => str_starts_with($content, "\x89PNG"),
            str_starts_with($mimeType, 'image/jpeg') => str_starts_with($prefix, "\xFF\xD8\xFF"),
            str_starts_with($mimeType, 'image/webp') => str_starts_with($prefix, 'RIFF') && str_contains(substr($content, 0, 16), 'WEBP'),
            str_starts_with($mimeType, 'audio/') => true,
            str_starts_with($mimeType, 'video/') => true,
            default => true,
        };
    }

    private function queueOcrIfEligible(ConversationAttachment $attachment): void
    {
        if ($attachment->direction !== 'inbound') {
            return;
        }

        if (! $attachment->organization?->hasFeature('document_ocr')) {
            return;
        }

        if (! $this->ocrService->isConfigured() || ! $this->ocrService->isEligible($attachment)) {
            return;
        }

        if ($attachment->ocrResult()->exists()) {
            return;
        }

        ProcessConversationAttachmentOcr::dispatch($attachment->id)->afterCommit();
    }

    private function queueTranscriptionIfEligible(ConversationAttachment $attachment): void
    {
        if ($attachment->direction !== 'inbound') {
            return;
        }

        if (! $attachment->organization?->hasFeature('audio_transcription')) {
            return;
        }

        if (! (bool) config('services.openai.transcription_automatic', false)) {
            Log::channel('transcriptions')->debug('Inbound audio transcription not queued: automatic transcription disabled.', [
                'attachment_id' => $attachment->id,
                'conversation_id' => $attachment->conversation_id,
                'queue' => config('services.openai.transcription_queue', 'transcriptions'),
            ]);

            return;
        }

        if (! $this->transcriptionService->isConfigured() || ! $this->transcriptionService->isEligible($attachment)) {
            Log::channel('transcriptions')->debug('Inbound audio transcription not queued: service disabled or attachment ineligible.', [
                'attachment_id' => $attachment->id,
                'conversation_id' => $attachment->conversation_id,
                'configured' => $this->transcriptionService->isConfigured(),
                'eligible' => $this->transcriptionService->isEligible($attachment),
                'mime_type' => $attachment->mime_type,
                'file_size' => $attachment->file_size,
            ]);

            return;
        }

        if ($attachment->transcription()->exists()) {
            Log::channel('transcriptions')->debug('Inbound audio transcription not queued: result already exists.', [
                'attachment_id' => $attachment->id,
                'conversation_id' => $attachment->conversation_id,
            ]);

            return;
        }

        ProcessConversationAudioTranscription::dispatch($attachment->id)->afterCommit();

        Log::channel('transcriptions')->info('Inbound audio transcription job dispatched.', [
            'attachment_id' => $attachment->id,
            'conversation_id' => $attachment->conversation_id,
            'organization_id' => $attachment->organization_id,
            'queue_connection' => config('queue.default'),
            'queue' => config('services.openai.transcription_queue', 'transcriptions'),
        ]);
    }
}
