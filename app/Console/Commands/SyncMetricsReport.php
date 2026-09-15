<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SyncMetricsReport extends Command
{
    protected $signature = 'sync:metrics {--hours=24}';

    protected $description = 'Aggregate AJAX JSON metrics using bounded histograms for the selected window.';

    public function handle(): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')))->toISOString();
        $result = [];
        foreach (glob(storage_path('logs/sync-*.jsonl')) ?: [] as $path) {
            foreach (new \SplFileObject($path) as $line) {
                $sample = json_decode($line, true)['context'] ?? null;
                if (! $sample || ($sample['timestamp'] ?? '') < $since) {
                    continue;
                }
                $endpoint = $sample['endpoint'];
                foreach (['sync_requests_total', 'sync_empty_total', 'sync_changes_total', 'sync_errors_total'] as $key) {
                    $result[$endpoint][$key] = ($result[$endpoint][$key] ?? 0) + $sample[$key];
                }
                foreach (['sync_duration_ms', 'sync_db_duration_ms', 'sync_response_bytes', 'sync_query_count'] as $key) {
                    $width = $key === 'sync_response_bytes' ? 1024 : 1;
                    $bucket = min(100000, (int) ceil($sample[$key] / $width));
                    $result[$endpoint][$key][$bucket] = ($result[$endpoint][$key][$bucket] ?? 0) + 1;
                }
            }
        }
        foreach ($result as &$endpoint) {
            foreach (['sync_duration_ms', 'sync_db_duration_ms', 'sync_response_bytes', 'sync_query_count'] as $key) {
                $values = $endpoint[$key];
                ksort($values, SORT_NUMERIC);
                $count = array_sum($values);
                $width = $key === 'sync_response_bytes' ? 1024 : 1;
                $endpoint[$key] = ['samples' => $count, 'bucket_width' => $width, 'overflow_bucket' => 100000 * $width];
                foreach ([50, 95, 99] as $percentile) {
                    $rank = (int) ceil($count * $percentile / 100);
                    $seen = 0;
                    foreach ($values as $bucket => $frequency) {
                        $seen += $frequency;
                        if ($seen >= $rank) {
                            $endpoint[$key]['p'.$percentile] = $bucket * $width;
                            break;
                        }
                    }
                }
            }
        }
        unset($endpoint);
        $this->line(json_encode(['since' => $since, 'endpoints' => $result], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
