<?php

namespace App\Console\Commands;

use App\Models\ConversationAttachment;
use App\Models\Organization;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class StorageReconcileCommand extends Command
{
    protected $signature = 'storage:reconcile {--organization= : Reconcile one organization ID}';

    protected $description = 'Reconcile organization attachment usage from database ledger records.';

    public function handle(StorageQuotaService $quotaService): int
    {
        $organizationOption = $this->option('organization');
        if ($organizationOption !== null && (! ctype_digit((string) $organizationOption) || (int) $organizationOption < 1)) {
            throw new InvalidArgumentException('The --organization option must be a positive organization ID.');
        }

        $organizations = Organization::query()
            ->when($organizationOption !== null, fn ($query) => $query->whereKey((int) $organizationOption))
            ->orderBy('id');

        if ($organizationOption !== null && ! $organizations->exists()) {
            $this->error('Organization not found.');

            return self::FAILURE;
        }

        $organizations->chunkById(100, function ($organizations) use ($quotaService): void {
            foreach ($organizations as $organization) {
                $calculated = (int) ConversationAttachment::query()
                    ->where('organization_id', $organization->id)
                    ->sum('file_size');
                if (Schema::hasTable('digital_products')) {
                    $calculated += (int) DB::table('digital_products')->where('organization_id', $organization->id)->sum('size_bytes');
                }
                $pendingDeletion = $quotaService->pendingDeletionBytes((int) $organization->id);
                $calculated += $pendingDeletion;
                if (Schema::hasTable('assistant_attachments')) {
                    $calculated += (int) DB::table('assistant_attachments')->where('organization_id', $organization->id)->sum('file_size');
                }
                $result = $quotaService->reconcile((int) $organization->id, $calculated);
                $difference = $result['calculated_bytes'] - $result['previous_bytes'];

                Log::info('Organization attachment storage reconciled from database ledger.', [
                    'organization_id' => $organization->id,
                    'previous_bytes' => $result['previous_bytes'],
                    'calculated_bytes' => $result['calculated_bytes'],
                    'pending_deletion_bytes' => $pendingDeletion,
                    'difference_bytes' => $difference,
                    'reconciled_at' => now()->toISOString(),
                ]);
                $this->line(sprintf(
                    'Organization %d: %d bytes (%d pending deletion, difference %+d).',
                    $organization->id,
                    $result['calculated_bytes'],
                    $pendingDeletion,
                    $difference,
                ));
            }
        });

        return self::SUCCESS;
    }
}
