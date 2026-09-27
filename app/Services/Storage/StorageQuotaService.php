<?php

namespace App\Services\Storage;

use App\Contracts\StorageQuotaResolver;
use App\Exceptions\StorageQuotaExceededException;
use App\Models\AttachmentDeletionOutbox;
use App\Models\Organization;
use App\Models\OrganizationStorageUsage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class StorageQuotaService
{
    public function __construct(private readonly StorageQuotaResolver $resolver) {}

    public function reserve(int $organizationId, int $bytes): string
    {
        if ($bytes < 0) {
            throw new RuntimeException('Storage reservation cannot be negative.');
        }

        $this->ensureUsageRow($organizationId);

        return DB::transaction(function () use ($organizationId, $bytes): string {
            $usage = OrganizationStorageUsage::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((bool) config('storage_quota.enabled', true)) {
                $organization = Organization::query()->findOrFail($organizationId);
                $quota = $this->resolver->quotaBytes($organization);
                $used = (int) $usage->used_bytes;
                $reserved = (int) $usage->reserved_bytes;
                $occupied = $used > PHP_INT_MAX - $reserved ? PHP_INT_MAX : $used + $reserved;
                if ($bytes > $quota - min($quota, $occupied)) {
                    throw new StorageQuotaExceededException;
                }
            }

            if ($bytes > 0) {
                $usage->reserved_bytes = (int) $usage->reserved_bytes + $bytes;
                $usage->save();
            }

            return (string) $usage->storage_uuid;
        });
    }

    public function commit(int $organizationId, int $bytes): void
    {
        $this->mutateReservation($organizationId, $bytes, true);
    }

    public function release(int $organizationId, int $bytes): void
    {
        $this->mutateReservation($organizationId, $bytes, false);
    }

    public function adjustUsed(int $organizationId, int $differenceBytes): void
    {
        $this->ensureUsageRow($organizationId);

        DB::transaction(function () use ($organizationId, $differenceBytes): void {
            $usage = OrganizationStorageUsage::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->firstOrFail();
            $used = (int) $usage->used_bytes;
            $usage->used_bytes = $differenceBytes >= 0
                ? min(PHP_INT_MAX, $used + $differenceBytes)
                : max(0, $used + $differenceBytes);
            $usage->save();
        });
    }

    public function reconcile(int $organizationId, int $usedBytes): array
    {
        $this->ensureUsageRow($organizationId);

        return DB::transaction(function () use ($organizationId, $usedBytes): array {
            $usage = OrganizationStorageUsage::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->firstOrFail();
            $previous = (int) $usage->used_bytes;
            $usage->forceFill([
                'used_bytes' => max(0, $usedBytes),
                'reconciled_at' => now(),
            ])->save();

            return ['previous_bytes' => $previous, 'calculated_bytes' => max(0, $usedBytes)];
        });
    }

    public function pendingDeletionBytes(int $organizationId): int
    {
        return (int) AttachmentDeletionOutbox::query()
            ->leftJoin('conversation_attachments', 'conversation_attachments.id', '=', 'attachment_deletion_outbox.conversation_attachment_id')
            ->where('attachment_deletion_outbox.organization_id', $organizationId)
            ->where('attachment_deletion_outbox.object_type', AttachmentDeletionOutbox::TYPE_ATTACHMENT)
            ->where('attachment_deletion_outbox.status', '!=', AttachmentDeletionOutbox::STATUS_DELETED)
            ->whereNull('conversation_attachments.id')
            ->sum('attachment_deletion_outbox.file_size');
    }

    public function releaseDeletedBytes(int $organizationId, int $bytes): bool
    {
        if ($bytes <= 0) {
            return true;
        }

        return DB::transaction(function () use ($organizationId, $bytes): bool {
            $usage = OrganizationStorageUsage::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->first();

            if (! $usage) {
                return false;
            }

            $usage->used_bytes = max(0, (int) $usage->used_bytes - $bytes);
            $usage->save();

            return true;
        });
    }

    public function snapshot(int $organizationId): array
    {
        $this->ensureUsageRow($organizationId);
        $usage = OrganizationStorageUsage::query()->where('organization_id', $organizationId)->firstOrFail();
        $organization = Organization::query()->findOrFail($organizationId);
        $quota = $this->resolver->quotaBytes($organization);
        $used = (int) $usage->used_bytes;
        $reserved = (int) $usage->reserved_bytes;
        $occupied = $used > PHP_INT_MAX - $reserved ? PHP_INT_MAX : $used + $reserved;
        $percent = $quota > 0 ? $this->percentage($occupied, $quota) : 100;
        $warningThreshold = $this->threshold($quota, 80);
        $strongWarningThreshold = $this->threshold($quota, 90);

        return [
            'used_bytes' => $used,
            'reserved_bytes' => $reserved,
            'pending_deletion_bytes' => $this->pendingDeletionBytes($organizationId),
            'occupied_bytes' => $occupied,
            'quota_bytes' => $quota,
            'available_bytes' => max(0, $quota - min($quota, $occupied)),
            'percent' => $percent,
            'status' => $occupied >= $quota ? 'blocked' : ($occupied >= $strongWarningThreshold ? 'strong_warning' : ($occupied >= $warningThreshold ? 'warning' : 'normal')),
            'enabled' => (bool) config('storage_quota.enabled', true),
            'storage_uuid' => (string) $usage->storage_uuid,
        ];
    }

    private function mutateReservation(int $organizationId, int $bytes, bool $commit): void
    {
        if ($bytes < 0) {
            throw new RuntimeException('Storage reservation cannot be negative.');
        }
        $this->ensureUsageRow($organizationId);

        DB::transaction(function () use ($organizationId, $bytes, $commit): void {
            $usage = OrganizationStorageUsage::query()
                ->where('organization_id', $organizationId)
                ->lockForUpdate()
                ->firstOrFail();
            if ((int) $usage->reserved_bytes < $bytes) {
                throw new RuntimeException('Storage reservation underflow prevented.');
            }

            $usage->reserved_bytes = (int) $usage->reserved_bytes - $bytes;
            if ($commit) {
                $usage->used_bytes = (int) $usage->used_bytes + $bytes;
            }
            $usage->save();
        });
    }

    private function ensureUsageRow(int $organizationId): void
    {
        if (! Organization::query()->whereKey($organizationId)->exists()) {
            throw new RuntimeException('Organization does not exist for storage accounting.');
        }

        DB::table('organization_storage_usages')->insertOrIgnore([
            'organization_id' => $organizationId,
            'storage_uuid' => (string) Str::uuid(),
            'used_bytes' => 0,
            'reserved_bytes' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function percentage(int $occupiedBytes, int $quotaBytes): int
    {
        if ($occupiedBytes >= $quotaBytes) {
            return 100;
        }

        for ($percent = 99; $percent >= 1; $percent--) {
            if ($occupiedBytes >= $this->threshold($quotaBytes, $percent)) {
                return $percent;
            }
        }

        return 0;
    }

    private function threshold(int $quotaBytes, int $percent): int
    {
        $quotient = intdiv($quotaBytes, 100);
        $remainder = $quotaBytes % 100;

        return ($quotient * $percent) + intdiv(($remainder * $percent) + 99, 100);
    }
}
