<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ChangeFeedRetention extends Command
{
    protected $signature = 'sync:retention {organization} {--before=} {--purge}';

    protected $description = 'Measure feed growth; explicit cutoff required for transactional prefix purge.';

    public function handle(): int
    {
        $organization = filter_var($this->argument('organization'), FILTER_VALIDATE_INT);
        if (! $organization || ! DB::table('organizations')->where('id', $organization)->exists()) {
            $this->error('Informe uma organização existente.');

            return self::FAILURE;
        }
        $base = DB::table('conversation_changes')->where('organization_id', $organization);
        $report = [
            'organization_id' => $organization,
            'rows' => (clone $base)->count(),
            'rows_last_hour' => (clone $base)->where('created_at', '>=', now()->subHour())->count(),
            'rows_last_day' => (clone $base)->where('created_at', '>=', now()->subDay())->count(),
            'oldest_at' => (clone $base)->min('created_at'),
            'storage_per_day' => null,
            'storage_note' => 'Requires comparable MySQL table-size snapshots over time; row counts are not disk bytes.',
        ];
        if ($this->option('before')) {
            $before = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->option('before'));
            if (! $before || $before->format('Y-m-d') !== $this->option('before') || $before >= new \DateTimeImmutable('today')) {
                $this->error('Use --before=YYYY-MM-DD anterior a hoje.');

                return self::FAILURE;
            }
            // Delete a contiguous ID prefix only. Backdated records beyond the first
            // retained row must never create holes behind a client's cursor.
            $firstRetained = (clone $base)->where('created_at', '>=', $before)->min('id');
            $cutoff = (int) (clone $base)->when($firstRetained, fn ($q) => $q->where('id', '<', $firstRetained))->max('id');
            $report['eligible_rows'] = (clone $base)->where('id', '<=', $cutoff)->count();
            $report['purged_through'] = $cutoff;
            if ($this->option('purge') && $cutoff) {
                $report['deleted'] = DB::transaction(function () use ($organization, $cutoff, $base) {
                    DB::table('conversation_change_watermarks')->insertOrIgnore(['organization_id' => $organization, 'purged_through' => 0]);
                    $watermark = DB::table('conversation_change_watermarks')->where('organization_id', $organization)->lockForUpdate()->first();
                    $deleted = (clone $base)->where('id', '<=', $cutoff)->delete();
                    DB::table('conversation_change_watermarks')->where('organization_id', $organization)
                        ->update(['purged_through' => max($cutoff, $watermark->purged_through)]);

                    return $deleted;
                });
            }
        } elseif ($this->option('purge')) {
            $this->error('Purge exige --before explícito; nenhuma retenção padrão foi definida.');

            return self::FAILURE;
        }
        $this->line(json_encode($report, JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
