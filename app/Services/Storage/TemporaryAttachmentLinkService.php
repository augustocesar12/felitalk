<?php

namespace App\Services\Storage;

use App\Models\ConversationAttachment;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\FiscalDocumentPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

final readonly class TemporaryAttachmentLinkService
{
    public function __construct(private AttachmentStorageService $storage) {}

    public function enabledFor(int $organizationId): bool
    {
        return $organizationId > 0
            && in_array((string) $organizationId, array_map('trim', explode(',', (string) config('attachments.temporary_links.organizations', ''))), true)
            && $this->storage->destinationDisk() === 'r2'
            && config('filesystems.disks.r2.visibility') === 'private'
            && parse_url((string) config('app.url'), PHP_URL_SCHEME) === 'https';
    }

    public function supports(?WhatsappInstance $instance): bool
    {
        return $instance !== null
            && ($instance->isCloudApiProvider() || $instance->isEvolutionProvider())
            && $this->enabledFor((int) $instance->organization_id);
    }

    public function requiredFor(UploadedFile $file, ?WhatsappInstance $instance): bool
    {
        $extension = strtolower($file->getClientOriginalExtension());

        return $this->supports($instance)
            && isset(FiscalDocumentPolicy::EXTENDED[$extension])
            && ($instance->isCloudApiProvider() || in_array($extension, ['xml', 'json'], true));
    }

    public function issue(ConversationAttachment $attachment): string
    {
        if (! $this->enabledFor((int) $attachment->organization_id)
            || $attachment->storage_disk !== 'r2'
            || $attachment->direction !== 'outbound'
            || $attachment->message?->direction !== 'outbound'
            || (int) $attachment->message?->organization_id !== (int) $attachment->organization_id
            || (int) $attachment->message?->conversation_id !== (int) $attachment->conversation_id
            || $attachment->media_type !== 'document'
            || ! isset(FiscalDocumentPolicy::EXTENDED[strtolower(pathinfo($attachment->original_name ?? '', PATHINFO_EXTENSION))])) {
            throw ValidationException::withMessages(['attachment' => ['Compartilhamento temporario indisponivel.']]);
        }

        $token = bin2hex(random_bytes(24));
        $attachment->forceFill([
            'temporary_link_digest' => hash('sha256', $token),
            'temporary_link_expires_at' => now()->addHours(24),
        ])->save();

        // The fragment is not sent to the HTTP server by link previews or GET requests.
        return rtrim((string) config('app.url'), '/').'/d#'.$token;
    }

    public function resolve(string $token): ?ConversationAttachment
    {
        if (preg_match('/\A[a-f0-9]{48}\z/D', $token) !== 1) {
            return null;
        }
        $attachment = ConversationAttachment::query()
            ->where('temporary_link_digest', hash('sha256', $token))
            ->where('temporary_link_expires_at', '>', now())
            ->with(['message', 'conversation', 'organization'])
            ->first();

        if (! $attachment
            || ! $this->enabledFor((int) $attachment->organization_id)
            || $attachment->storage_disk !== 'r2'
            || $attachment->direction !== 'outbound'
            || $attachment->media_type !== 'document'
            || ! $attachment->organization?->is_active
            || ! $attachment->message
            || $attachment->message->direction !== 'outbound'
            || $attachment->message->isDeletedFromPanel()
            || (int) $attachment->message->organization_id !== (int) $attachment->organization_id
            || (int) $attachment->message->conversation_id !== (int) $attachment->conversation_id
            || ! $attachment->conversation
            || (int) $attachment->conversation->organization_id !== (int) $attachment->organization_id
            || ! isset(FiscalDocumentPolicy::EXTENDED[strtolower(pathinfo($attachment->original_name ?? '', PATHINFO_EXTENSION))])) {
            return null;
        }

        return $attachment;
    }

    public function downloadUrl(ConversationAttachment $attachment): string
    {
        $filename = str_replace(['/', '\\', '%', "\r", "\n", "\0"], '_', $attachment->display_name);
        $fallback = preg_replace('/[^\x20-\x7e]/', '_', $filename) ?: 'documento';
        $disposition = HeaderUtils::makeDisposition('attachment', $filename, $fallback);

        return $this->storage->temporaryUrl($attachment, now()->addMinutes(2), [
            'ResponseContentType' => 'application/octet-stream',
            'ResponseContentDisposition' => $disposition,
            'ResponseCacheControl' => 'private, no-store',
        ]);
    }
}
