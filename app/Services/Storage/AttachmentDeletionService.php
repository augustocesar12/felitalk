<?php

namespace App\Services\Storage;

use App\Jobs\DeleteAttachmentObject;
use App\Models\AttachmentDeletionOutbox;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\Organization;
use App\Models\OrganizationStorageUsage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AttachmentDeletionService
{
    public function __construct(
        private readonly AttachmentStorageService $storage,
        private readonly StorageQuotaService $quota,
    ) {}

    public function stageAttachment(ConversationAttachment $attachment, string $reason = 'attachment_deleted'): AttachmentDeletionOutbox
    {
        $storageUuid = OrganizationStorageUsage::query()
            ->where('organization_id', $attachment->organization_id)
            ->value('storage_uuid');

        return $this->stage(
            (int) $attachment->organization_id,
            is_string($storageUuid) ? $storageUuid : $this->uuidFromPath((string) $attachment->storage_path),
            AttachmentDeletionOutbox::TYPE_ATTACHMENT,
            (string) $attachment->storage_disk,
            (string) $attachment->storage_path,
            (int) $attachment->file_size,
            $reason,
            (int) $attachment->id,
        );
    }

    public function stageMessage(ConversationMessage $message, string $reason = 'message_deleted'): void
    {
        $this->stageQuery(
            ConversationAttachment::query()
                ->where('organization_id', $message->organization_id)
                ->where('conversation_message_id', $message->id),
            $reason,
        );
    }

    public function stageConversation(Conversation $conversation, string $reason = 'conversation_deleted'): void
    {
        $this->stageQuery(
            ConversationAttachment::query()
                ->where('organization_id', $conversation->organization_id)
                ->where('conversation_id', $conversation->id),
            $reason,
        );
    }

    public function stageOrganization(Organization $organization): void
    {
        $usage = OrganizationStorageUsage::query()->where('organization_id', $organization->id)->first();
        $storageUuid = $usage?->storage_uuid;
        $digitalDisks = Schema::hasTable('digital_products')
            ? DB::table('digital_products')->where('organization_id', $organization->id)->distinct()->pluck('storage_disk')
            : collect();
        $disks = ConversationAttachment::query()
            ->where('organization_id', $organization->id)
            ->distinct()
            ->pluck('storage_disk')
            ->filter()
            ->merge($digitalDisks)
            ->push((string) config('attachments.disk', 'local'))
            ->unique()
            ->values();

        $this->stageQuery(
            ConversationAttachment::query()->where('organization_id', $organization->id),
            'organization_deleted',
        );

        if (is_string($storageUuid) && $storageUuid !== '') {
            foreach ($disks as $disk) {
                $this->stage(
                    (int) $organization->id,
                    $storageUuid,
                    AttachmentDeletionOutbox::TYPE_ORGANIZATION_PREFIX,
                    (string) $disk,
                    'organizations/'.$storageUuid,
                    0,
                    'organization_deleted',
                    null,
                );
            }
        }
    }

    public function process(int $outboxId): void
    {
        $outbox = DB::transaction(function () use ($outboxId): ?AttachmentDeletionOutbox {
            $record = AttachmentDeletionOutbox::query()->lockForUpdate()->find($outboxId);
            if (! $record || $record->status === AttachmentDeletionOutbox::STATUS_DELETED) {
                return null;
            }
            if ($record->status === AttachmentDeletionOutbox::STATUS_PROCESSING
                && $record->available_at?->isFuture()) {
                return null;
            }

            $record->forceFill([
                'status' => AttachmentDeletionOutbox::STATUS_PROCESSING,
                'attempts' => (int) $record->attempts + 1,
                'last_attempt_at' => now(),
                'available_at' => now()->addMinutes(5),
                'last_error_code' => null,
            ])->save();

            return $record->fresh();
        });

        if (! $outbox) {
            return;
        }

        if ($outbox->object_type === AttachmentDeletionOutbox::TYPE_ATTACHMENT
            && $outbox->conversation_attachment_id !== null
            && ConversationAttachment::query()->whereKey($outbox->conversation_attachment_id)->exists()) {
            $outbox->forceFill([
                'status' => AttachmentDeletionOutbox::STATUS_PENDING,
                'available_at' => now()->addMinutes(5),
                'last_error_code' => 'source_record_still_exists',
            ])->save();

            return;
        }

        try {
            if ($outbox->object_type === AttachmentDeletionOutbox::TYPE_ORGANIZATION_PREFIX) {
                $this->storage->deleteDirectory((string) $outbox->storage_disk, (string) $outbox->storage_path);
            } else {
                $this->storage->deleteObjectIdempotently((string) $outbox->storage_disk, (string) $outbox->storage_path);
            }

            DB::transaction(function () use ($outbox): void {
                $record = AttachmentDeletionOutbox::query()->lockForUpdate()->findOrFail($outbox->id);
                if ($record->status === AttachmentDeletionOutbox::STATUS_DELETED) {
                    return;
                }

                if ($record->object_type === AttachmentDeletionOutbox::TYPE_ATTACHMENT && (int) $record->file_size > 0) {
                    $this->quota->releaseDeletedBytes((int) $record->organization_id, (int) $record->file_size);
                }

                $record->forceFill([
                    'status' => AttachmentDeletionOutbox::STATUS_DELETED,
                    'deleted_at' => now(),
                    'available_at' => null,
                    'last_error_code' => null,
                ])->save();
            });
        } catch (Throwable $exception) {
            AttachmentDeletionOutbox::query()->whereKey($outbox->id)->update([
                'status' => AttachmentDeletionOutbox::STATUS_FAILED,
                'available_at' => now()->addSeconds(min(3600, 30 * (2 ** min(6, (int) $outbox->attempts)))),
                'last_error_code' => $exception::class,
                'updated_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function dispatchPendingForOrganization(int $organizationId): void
    {
        $ids = AttachmentDeletionOutbox::query()
            ->where('organization_id', $organizationId)
            ->whereIn('status', [AttachmentDeletionOutbox::STATUS_PENDING, AttachmentDeletionOutbox::STATUS_FAILED])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        DB::afterCommit(function () use ($ids): void {
            foreach ($ids as $id) {
                DeleteAttachmentObject::dispatch($id);
            }
        });
    }

    private function stageQuery(Builder $query, string $reason): void
    {
        $query->orderBy('id')->chunkById(100, function ($attachments) use ($reason): void {
            foreach ($attachments as $attachment) {
                $this->stageAttachment($attachment, $reason);
            }
        });
    }

    private function stage(
        int $organizationId,
        ?string $storageUuid,
        string $objectType,
        string $disk,
        string $path,
        int $fileSize,
        string $reason,
        ?int $attachmentId,
    ): AttachmentDeletionOutbox {
        $hash = hash('sha256', $objectType."\0".$disk."\0".$path);
        $record = AttachmentDeletionOutbox::query()->firstOrCreate(
            ['object_key_hash' => $hash],
            [
                'organization_id' => $organizationId,
                'conversation_attachment_id' => $attachmentId,
                'organization_storage_uuid' => $storageUuid,
                'object_type' => $objectType,
                'storage_disk' => $disk,
                'storage_path' => $path,
                'file_size' => max(0, $fileSize),
                'reason' => $reason,
                'status' => AttachmentDeletionOutbox::STATUS_PENDING,
                'available_at' => now(),
            ],
        );

        return $record;
    }

    private function uuidFromPath(string $path): ?string
    {
        if (preg_match('~^organizations/([0-9a-f-]{36})/~i', $path, $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }
}
