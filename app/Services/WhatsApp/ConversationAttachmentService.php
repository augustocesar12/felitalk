<?php

namespace App\Services\WhatsApp;

use App\Exceptions\StorageQuotaExceededException;
use App\Jobs\CaptureInboundConversationAttachment;
use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\Storage\AttachmentStorageService;
use App\Services\Storage\StorageQuotaService;
use App\Services\Storage\TemporaryAttachmentLinkService;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class ConversationAttachmentService
{
    public const CAPTURE_PENDING = 'pending';

    public const CAPTURE_CAPTURED = 'captured';

    public const CAPTURE_QUOTA_BLOCKED = 'quota_blocked';

    public const CAPTURE_PROVIDER_FAILED = 'provider_failed';

    public const CAPTURE_STORAGE_FAILED = 'storage_failed';

    public const CAPTURE_REJECTED = 'rejected_document';

    public const STORAGE_DISK = 'local';

    /**
     * @var array<string, array{label:string, extensions:array<int, string>, mime_prefixes:array<int, string>}>
     */
    private const DEFINITIONS = [
        'image' => [
            'label' => 'imagem',
            'extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'mime_prefixes' => ['image/jpeg', 'image/png', 'image/webp'],
        ],
        'document' => [
            'label' => 'documento',
            'extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'xml', 'json', 'txt', 'csv', 'cer', 'zip', 'rar'],
            'mime_prefixes' => [
                'application/pdf',
                FiscalDocumentPolicy::JSON,
                'text/json',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ],
        ],
        'audio' => [
            'label' => 'audio',
            'extensions' => ['mp3', 'ogg', 'm4a'],
            'mime_prefixes' => ['audio/mpeg', 'audio/ogg', 'audio/mp4', 'audio/x-m4a'],
        ],
        'video' => [
            'label' => 'video',
            'extensions' => ['mp4', 'webm'],
            'mime_prefixes' => ['video/mp4', 'video/webm'],
        ],
    ];

    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly ConversationAttachmentOcrService $ocrService,
        private readonly ConversationAudioTranscriptionService $transcriptionService,
        private readonly AttachmentStorageService $storageService,
        private readonly StorageQuotaService $quotaService,
    ) {}

    public function inputAcceptAttribute(?WhatsappInstance $instance = null, bool $allowTemporaryLink = false): string
    {
        return implode(',', [
            '.jpg', '.jpeg', '.png', '.webp',
            '.pdf', '.doc', '.docx', '.xls', '.xlsx', '.txt',
            ...($instance?->isCloudApiProvider() && ! ($allowTemporaryLink && app(TemporaryAttachmentLinkService::class)->supports($instance)) ? [] : array_map(
                fn (string $extension) => '.'.$extension,
                array_filter(array_keys(FiscalDocumentPolicy::EXTENDED), fn (string $extension) => FiscalDocumentPolicy::available($extension))
            )),
            '.mp3', '.ogg', '.m4a',
            '.mp4', '.webm',
        ]);
    }

    public function rulesSummary(): string
    {
        $fileRules = collect(self::DEFINITIONS)->map(fn ($definition, $type) => ucfirst($definition['label']).': '.implode(', ', $definition['extensions']).' ate '.$this->formatBytes($this->maxBytes($type)).'.'
        )->implode(' ');

        return $fileRules.' Lote: ate '.$this->maximumBatchFiles().' arquivos e '.$this->formatBytes($this->maximumBatchBytes()).' no total.';
    }

    public function maximumUploadKilobytes(): int
    {
        return (int) (max(array_map(fn ($type) => $this->maxBytes($type), array_keys(self::DEFINITIONS))) / 1024);
    }

    public function maximumBatchFiles(): int
    {
        return min(50, max(1, (int) config('attachments.batch.max_files', 10)));
    }

    public function maximumBatchBytes(): int
    {
        return min(1000, max(1, (int) config('attachments.batch.max_total_mb', 100))) * 1024 * 1024;
    }

    public function validateUploadedAttachment(UploadedFile $file, string $validationKey = 'attachment', ?WhatsappInstance $instance = null, bool $allowTemporaryLink = false): void
    {
        $this->validatedUploadType($file, $validationKey, $instance, $allowTemporaryLink);
    }

    /** @return array{string, string} */
    private function validatedUploadType(UploadedFile $file, string $validationKey, ?WhatsappInstance $instance, bool $allowTemporaryLink = false): array
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $mime = strtolower((string) ($file->getMimeType() ?: 'application/octet-stream'));
        if (FiscalDocumentPolicy::isPrivateKeyFormat($extension, $mime)) {
            throw ValidationException::withMessages([$validationKey => ['Certificados com chave privada nao podem ser enviados como anexos comuns.']]);
        }

        if (FiscalDocumentPolicy::isJson($mime) && $extension !== 'json') {
            throw ValidationException::withMessages([$validationKey => ['Documento JSON deve utilizar a extensao .json.']]);
        }

        if (isset(FiscalDocumentPolicy::EXTENDED[$extension]) || $extension === 'txt' || FiscalDocumentPolicy::isXml($mime)) {
            $this->assertSupportedSize('document', (int) $file->getSize(), $validationKey);
            if ($instance?->isCloudApiProvider() && isset(FiscalDocumentPolicy::EXTENDED[$extension])
                && ! ($allowTemporaryLink && app(TemporaryAttachmentLinkService::class)->requiredFor($file, $instance))) {
                throw ValidationException::withMessages([$validationKey => [strtoupper($extension).' nao consta nos formatos de documento suportados pela WhatsApp Cloud API. Utilize um canal compativel ou outro meio seguro.']]);
            }
            if (! FiscalDocumentPolicy::available($extension)) {
                throw ValidationException::withMessages([$validationKey => ['Validacao de '.strtoupper($extension).' indisponivel neste servidor.']]);
            }
            $bytes = file_get_contents($file->getPathname());
            if (! FiscalDocumentPolicy::acceptedMime($extension, $mime) || ! is_string($bytes) || ! FiscalDocumentPolicy::valid($extension, $bytes)) {
                throw ValidationException::withMessages([$validationKey => ['Documento invalido ou restrito: '.strtoupper($extension).'.']]);
            }

            return ['document', FiscalDocumentPolicy::EXTENDED[$extension] ?? FiscalDocumentPolicy::TEXT];
        }

        $mediaType = $this->detectMediaType($extension, $mime);
        if (! $mediaType) {
            throw ValidationException::withMessages([$validationKey => ['Tipo de anexo nao suportado.']]);
        }
        $this->assertSupportedSize($mediaType, (int) $file->getSize(), $validationKey);

        return [$mediaType, $mime];
    }

    public function reserveQuota(int $organizationId, int $bytes): string
    {
        return $this->quotaService->reserve($organizationId, $bytes);
    }

    public function releaseQuota(int $organizationId, int $bytes): void
    {
        $this->quotaService->release($organizationId, $bytes);
    }

    public function quotaSnapshot(int $organizationId): array
    {
        return $this->quotaService->snapshot($organizationId);
    }

    public function compensateStoredAttachment(array $attributes, int $organizationId, int $messageId): bool
    {
        try {
            if (! $this->storageService->delete((string) $attributes['storage_disk'], (string) $attributes['storage_path'])) {
                throw new RuntimeException('Storage did not confirm attachment compensation.');
            }

            return true;
        } catch (Throwable $exception) {
            $this->quotaService->commit($organizationId, (int) ($attributes['file_size'] ?? 0));
            Log::error('Attachment storage compensation failed.', [
                'organization_id' => $organizationId,
                'message_id' => $messageId,
                'exception' => $exception::class,
            ]);

            return false;
        }
    }

    public function storeBinaryAttachment(int $organizationId, string $binary, string $filename): array
    {
        $bytes = strlen($binary);
        $storageUuid = $this->quotaService->reserve($organizationId, $bytes);
        try {
            $stored = $this->storageService->storeBinary($binary, $filename, $storageUuid);

            return array_merge($stored, [
                'file_size' => $bytes,
                'quota_reserved' => true,
            ]);
        } catch (Throwable $exception) {
            $this->quotaService->release($organizationId, $bytes);
            throw $exception;
        }
    }

    private function maxBytes(string $mediaType): int
    {
        return min(100, max(1, (int) config('attachments.max_mb.'.$mediaType, 20))) * 1024 * 1024;
    }

    public function queueInboundCapture(ConversationMessage $message): void
    {
        if ($message->direction !== 'inbound' || ! isset(self::DEFINITIONS[$message->message_type]) || blank($message->media_url)) {
            return;
        }

        $capture = $message->payload['media_capture'] ?? null;
        if (! is_array($capture)) {
            $this->updateMediaCaptureState($message, self::CAPTURE_PENDING);
        }

        try {
            CaptureInboundConversationAttachment::dispatch($message->id, (int) $message->organization_id)->afterCommit();
        } catch (Throwable $exception) {
            // The persisted inbound event also schedules capture when processed.
            Log::warning('Inbound attachment capture could not be queued.', [
                'organization_id' => $message->organization_id,
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->id,
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * @return array{media_type:string,mime_type:string,file_size:int,display_name:string,original_name:?string,stored_name:string,storage_path:string,storage_disk:string,metadata:array<string,mixed>}
     */
    public function storeUploadedAttachment(
        Conversation $conversation,
        ConversationMessage $message,
        UploadedFile $file,
        string $validationKey = 'attachment',
        ?string $storageUuid = null,
        bool $allowTemporaryLink = false
    ): array {
        [$mediaType, $mimeType] = $this->validatedUploadType($file, $validationKey, $conversation->whatsappInstance, $allowTemporaryLink);
        $originalName = $file->getClientOriginalName() ?: null;
        $fileSize = (int) $file->getSize();

        $displayName = $this->friendlyDisplayName($originalName, $mediaType, $mimeType);
        $reservedHere = $storageUuid === null;
        $storageUuid ??= $this->quotaService->reserve((int) $conversation->organization_id, $fileSize);
        try {
            $stored = $this->storageService->storeUploaded($file, $storageUuid);
        } catch (Throwable $exception) {
            if ($reservedHere) {
                $this->quotaService->release((int) $conversation->organization_id, $fileSize);
            }
            throw $exception;
        }

        return [
            'media_type' => $mediaType,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'display_name' => $displayName,
            'original_name' => $originalName,
            'stored_name' => $stored['stored_name'],
            'storage_path' => $stored['storage_path'],
            'storage_disk' => $stored['storage_disk'],
            'quota_reserved' => true,
            'metadata' => [
                'source' => 'panel_upload',
                'client_extension' => strtolower((string) $file->getClientOriginalExtension()),
            ],
        ];
    }

    public function createAttachmentRecord(ConversationMessage $message, array $attributes): ConversationAttachment
    {
        return DB::transaction(function () use ($message, $attributes): ConversationAttachment {
            $attachment = ConversationAttachment::query()->create([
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
            if (($attributes['quota_reserved'] ?? false) === true) {
                $this->quotaService->commit((int) $message->organization_id, (int) $attributes['file_size']);
            }

            return $attachment;
        });
    }

    public function captureInboundAttachment(ConversationMessage $message): ?ConversationAttachment
    {
        // All providers and retries share the same lock. No duplicate record or
        // concurrent file write while another worker is downloading this media.
        return Cache::lock('inbound-attachment:'.$message->organization_id.':'.$message->id, 240)
            ->block(5, fn () => $this->captureInboundAttachmentLocked($message));
    }

    private function captureInboundAttachmentLocked(ConversationMessage $message): ?ConversationAttachment
    {
        if (! in_array($message->message_type, array_keys(self::DEFINITIONS), true)) {
            return null;
        }

        $existing = $message->attachments()->first();
        if (! $existing && $message->mediaCaptureStatus() === self::CAPTURE_REJECTED) {
            return null;
        }

        if ($existing) {
            $this->updateMediaCaptureState($message, self::CAPTURE_CAPTURED, [
                'attachment_id' => $existing->id,
            ]);
            $this->queueOcrIfEligible($existing);
            $this->queueTranscriptionIfEligible($existing);

            return $existing;
        }

        $metadata = $this->extractInboundMetadata($message);
        $mediaUrl = $metadata['provider_url'] ?? $message->media_url;

        if (! is_string($mediaUrl) || $mediaUrl === '') {
            return null;
        }

        $capture = $message->payload['media_capture'] ?? [];
        $this->updateMediaCaptureState($message, self::CAPTURE_PENDING, [
            'attempts' => (int) ($capture['attempts'] ?? 0) + 1,
            'last_attempt_at' => now()->toISOString(),
        ]);

        try {
            $binary = $this->fetchInboundAttachmentBinary($message, $mediaUrl);
        } catch (Throwable $exception) {
            $this->updateMediaCaptureState($message, self::CAPTURE_PROVIDER_FAILED, [
                'last_error_code' => $exception::class,
                'last_error_at' => now()->toISOString(),
            ]);
            throw $exception;
        }
        // Provider-reported lengths may be stale or incorrect.
        $fileSize = strlen($binary);
        $mimeType = strtolower((string) ($metadata['mime_type'] ?? $message->media_mime_type ?? $this->dataUriMimeType($mediaUrl) ?? 'application/octet-stream'));
        $mediaType = $this->detectMediaTypeFromMessage($message->message_type, $mimeType);

        if (! $mediaType) {
            throw new RuntimeException('O tipo do anexo recebido nao e suportado.');
        }

        $this->assertSupportedSize($mediaType, $fileSize);

        $originalName = filled($metadata['original_name'] ?? null)
            ? $metadata['original_name']
            : ucfirst(self::DEFINITIONS[$mediaType]['label']).' '.($message->created_at?->format('Ymd-His') ?? $message->id);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $documentExtension = isset(FiscalDocumentPolicy::EXTENDED[$extension]) || $extension === 'txt'
            ? $extension
            : (FiscalDocumentPolicy::isXml($mimeType) || FiscalDocumentPolicy::isJson($mimeType) || $extension === '' ? FiscalDocumentPolicy::mimeExtension($mimeType) : null);
        $invalidDocument = false;
        if ($documentExtension !== null) {
            $detectedMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($binary) ?: 'application/octet-stream';
            $invalidDocument = $mediaType !== 'document'
                || ! FiscalDocumentPolicy::acceptedMime($documentExtension, $detectedMime)
                || ! FiscalDocumentPolicy::valid($documentExtension, $binary);
        }
        if (FiscalDocumentPolicy::isPrivateKeyFormat($extension, $mimeType) || $invalidDocument) {
            $this->updateMediaCaptureState($message, self::CAPTURE_REJECTED, [
                'last_error_code' => 'invalid_or_restricted_document',
                'last_error_at' => now()->toISOString(),
            ]);

            return null;
        }
        if ($documentExtension !== null) {
            $mimeType = FiscalDocumentPolicy::EXTENDED[$documentExtension] ?? FiscalDocumentPolicy::TEXT;
        }
        $displayName = $this->friendlyDisplayName($originalName, $mediaType, $mimeType);
        try {
            $storageUuid = $this->quotaService->reserve((int) $message->organization_id, $fileSize);
        } catch (StorageQuotaExceededException $exception) {
            $this->updateMediaCaptureState($message, self::CAPTURE_QUOTA_BLOCKED, [
                'last_error_code' => 'storage_quota_exceeded',
                'last_error_at' => now()->toISOString(),
            ]);
            throw $exception;
        }
        $stored = null;
        try {
            $stored = $this->storageService->storeBinary($binary, $displayName, $storageUuid);
            $attachment = $this->createAttachmentRecord($message, [
                'media_type' => $mediaType,
                'mime_type' => $mimeType,
                'file_size' => $fileSize,
                'display_name' => $displayName,
                'original_name' => $metadata['original_name'] ?? null,
                'stored_name' => $stored['stored_name'],
                'storage_path' => $stored['storage_path'],
                'storage_disk' => $stored['storage_disk'],
                'quota_reserved' => true,
                'metadata' => [
                    'source' => 'webhook_download',
                    'provider_url' => str_starts_with(strtolower(ltrim($mediaUrl)), 'data:') ? null : $mediaUrl,
                    'caption' => $metadata['caption'] ?? null,
                ],
            ]);
        } catch (Throwable $exception) {
            $compensated = true;
            if (is_array($stored)) {
                $compensated = $this->compensateStoredAttachment($stored, (int) $message->organization_id, (int) $message->id);
            }
            if ($compensated) {
                $this->quotaService->release((int) $message->organization_id, $fileSize);
            }
            $this->updateMediaCaptureState($message, self::CAPTURE_STORAGE_FAILED, [
                'last_error_code' => $exception::class,
                'last_error_at' => now()->toISOString(),
            ]);
            throw $exception;
        }

        $this->updateMediaCaptureState($message, self::CAPTURE_CAPTURED, [
            'attachment_id' => $attachment->id,
            'captured_at' => now()->toISOString(),
        ]);

        $this->queueOcrIfEligible($attachment);
        $this->queueTranscriptionIfEligible($attachment);

        return $attachment;
    }

    private function updateMediaCaptureState(ConversationMessage $message, string $status, array $attributes = []): void
    {
        $message->refresh();
        $payload = $message->payload ?? [];
        $capture = is_array($payload['media_capture'] ?? null) ? $payload['media_capture'] : [];
        $capture = array_merge($capture, $attributes, ['status' => $status]);

        if ($status === self::CAPTURE_CAPTURED) {
            unset($capture['last_error_code'], $capture['last_error_at']);
        }

        $payload['media_capture'] = $capture;
        $message->forceFill(['payload' => $payload])->saveQuietly();
    }

    public function ensureDecryptedContent(ConversationAttachment $attachment): ConversationAttachment
    {
        $attachment->loadMissing('message.whatsappInstance');
        if (! $this->storageService->exists($attachment)) {
            return $attachment;
        }

        $content = $this->storageService->get($attachment);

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

        if (! $this->storageService->put($attachment, $binary)) {
            throw new RuntimeException('Recovered attachment could not be written to storage.');
        }

        $newSize = strlen($binary);
        DB::transaction(function () use ($attachment, $newSize): void {
            $this->quotaService->adjustUsed((int) $attachment->organization_id, $newSize - (int) $attachment->file_size);
            $attachment->forceFill([
                'file_size' => $newSize,
                'metadata' => array_merge($attachment->metadata ?? [], [
                    'recovered_at' => now()->toISOString(),
                    'recovered_via' => 'evolution_base64',
                ]),
            ])->save();
        });

        return $attachment->refresh();
    }

    public function canUserViewAttachment(?User $user, ConversationAttachment $attachment, DepartmentHierarchyService $hierarchyService): bool
    {
        $visibleDepartmentIds = $hierarchyService->visibleDepartmentIdsForUser($user, $attachment->organization_id);

        if (in_array($attachment->department_id, $visibleDepartmentIds, true)) {
            return true;
        }

        $conversation = $attachment->conversation;

        return $conversation !== null
            && $conversation->organization_id === $attachment->organization_id
            && $hierarchyService->canViewFullCurrentHistory($conversation, $user);
    }

    /**
     * @return array<string, mixed>
     */
    public function extractInboundMetadata(ConversationMessage $message): array
    {
        $payload = $message->payload ?? [];
        $data = $payload['data'] ?? $payload;
        $innerMessage = $data['message'] ?? $data['Message'] ?? [];

        $cloudDocument = data_get($payload, 'entry.0.changes.0.value.messages.0.document', []);
        $cloudDocument = is_array($cloudDocument) ? $cloudDocument : [];

        $messageNode = match ($message->message_type) {
            'image' => $innerMessage['imageMessage'] ?? [],
            'audio' => $innerMessage['audioMessage'] ?? [],
            'video' => $innerMessage['videoMessage'] ?? [],
            'document' => $innerMessage['documentMessage'] ?? [],
            default => [],
        };

        return [
            'provider_url' => $this->inboundProviderReference($data, $innerMessage, $messageNode),
            'mime_type' => $data['mimetype']
                ?? $data['mimeType']
                ?? $messageNode['mimetype']
                ?? $messageNode['mimeType']
                ?? $cloudDocument['mime_type']
                ?? null,
            'original_name' => $data['fileName']
                ?? $data['file_name']
                ?? $messageNode['fileName']
                ?? $messageNode['title']
                ?? $cloudDocument['filename']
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
            foreach ($definition['mime_prefixes'] as $allowedMime) {
                if ($mimeType === $allowedMime || str_starts_with($mimeType, $allowedMime.';')) {
                    return $mediaType;
                }
            }
        }

        foreach (self::DEFINITIONS as $mediaType => $definition) {
            if (in_array($extension, $definition['extensions'], true)) {
                return $mediaType;
            }
        }

        return null;
    }

    private function inboundProviderReference(array ...$nodes): ?string
    {
        $references = [];

        foreach ($nodes as $node) {
            foreach (['mediaUrl', 'media_url', 'URL', 'url', 'directPath'] as $field) {
                if (is_string($node[$field] ?? null) && trim($node[$field]) !== '') {
                    $references[] = trim($node[$field]);
                }
            }
        }

        return collect($references)->first(
            fn (string $reference): bool => str_starts_with(strtolower($reference), 'http://')
                || str_starts_with(strtolower($reference), 'https://')
        ) ?? ($references[0] ?? null);
    }

    private function detectMediaTypeFromMessage(string $messageType, string $mimeType): ?string
    {
        if (isset(self::DEFINITIONS[$messageType])) {
            return $messageType;
        }

        return $this->detectMediaType('', $mimeType);
    }

    private function assertSupportedSize(string $mediaType, int $fileSize, string $validationKey = 'attachment'): void
    {
        $definition = self::DEFINITIONS[$mediaType] ?? null;

        if (! $definition) {
            throw ValidationException::withMessages([
                $validationKey => ['Tipo de anexo nao suportado.'],
            ]);
        }

        if ($fileSize > $this->maxBytes($mediaType)) {
            throw ValidationException::withMessages([
                $validationKey => [
                    sprintf(
                        'O arquivo excede o limite para %s (%s).',
                        $definition['label'],
                        $this->formatBytes($this->maxBytes($mediaType))
                    ),
                ],
            ]);
        }
    }

    private function friendlyDisplayName(?string $originalName, string $mediaType, string $mimeType): string
    {
        $defaultBaseName = self::DEFINITIONS[$mediaType]['label'] ?? 'arquivo';
        $sanitizedOriginal = trim((string) $originalName);

        $baseName = pathinfo($sanitizedOriginal, PATHINFO_FILENAME);

        $baseName = preg_replace('/[^\pL\pN\-\._ ]+/u', '', $baseName) ?? '';
        $baseName = preg_replace('/\s+/', ' ', trim($baseName)) ?? '';

        if ($baseName === '') {
            $baseName = ucfirst($defaultBaseName).' '.now()->format('Ymd-His');
        }

        $resolvedExtension = $this->extensionFromNameOrMime($sanitizedOriginal, $mimeType);

        return $resolvedExtension !== ''
            ? sprintf('%s.%s', $baseName, $resolvedExtension)
            : $baseName;
    }

    private function extensionFromNameOrMime(string $name, string $mimeType): string
    {
        $normalizedMime = strtolower(trim(explode(';', $mimeType, 2)[0]));
        $mimeExtension = config('attachments.mime_extensions', [])[$normalizedMime] ?? null;
        if (is_string($mimeExtension) && $mimeExtension !== '') {
            return $mimeExtension;
        }

        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        if ($extension !== '') {
            return $extension;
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
        $mediaUrl = ltrim($mediaUrl);
        if (str_starts_with(strtolower($mediaUrl), 'data:')) {
            $comma = strpos($mediaUrl, ',');
            if ($comma === false || ! preg_match('/;base64\s*$/i', substr($mediaUrl, 0, $comma))) {
                throw new RuntimeException('Data URI do anexo recebido e invalido ou nao utiliza Base64.');
            }

            $encoded = preg_replace('/\s+/', '', substr($mediaUrl, $comma + 1)) ?? '';
            $maxBytes = $this->maxBytes($message->message_type);
            if (strlen($encoded) > 4 * (int) ceil($maxBytes / 3)) {
                throw new RuntimeException('O anexo recebido excede o limite de tamanho.');
            }
            $binary = base64_decode($encoded, true);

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

    private function dataUriMimeType(string $mediaUrl): ?string
    {
        return preg_match('/^data:([^,]+);base64,/i', ltrim($mediaUrl), $matches) === 1
            ? trim($matches[1])
            : null;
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

        $pilotAutomatic = in_array((int) $attachment->organization_id, config('mobile.pilot_organization_ids', []), true);
        if (! (bool) config('services.openai.transcription_automatic', false) && ! $pilotAutomatic) {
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
