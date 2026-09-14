<?php

namespace App\Services\Realtime;

use App\Models\ConversationChange;
use Illuminate\Support\Collection;

class RealtimeLatencyReport
{
    public function generate(int $hours = 24): array
    {
        $records = ConversationChange::query()
            ->where('created_at', '>=', now()->subHours($hours))
            ->whereNotNull('message_id')
            ->get();

        return [
            'sample_size' => $records->count(),
            'provider_to_webhook' => $this->segment($records, 'provider_received_at', 'webhook_received_at'),
            'webhook_to_persisted' => $this->segment($records, 'webhook_received_at', 'message_persisted_at'),
            'persisted_to_event' => $this->segment($records, 'message_persisted_at', 'created_at'),
            'event_to_job' => $this->segment($records, 'created_at', 'job_started_at'),
            'event_to_broadcast' => $this->segment($records, 'created_at', 'broadcast_dispatched_at'),
            'broadcast_to_browser' => $this->segment($records, 'broadcast_dispatched_at', 'client_received_at'),
            'browser_to_rendered' => $this->segment($records, 'client_received_at', 'ui_rendered_at'),
            'webhook_to_rendered' => $this->segment($records, 'webhook_received_at', 'ui_rendered_at'),
        ];
    }

    private function segment(Collection $records, string $start, string $end): array
    {
        $values = $records
            ->filter(fn (ConversationChange $record) => $record->{$start} && $record->{$end})
            ->map(fn (ConversationChange $record) => max(0, $record->{$start}->diffInMilliseconds($record->{$end})))
            ->sort()
            ->values();

        return [
            'samples' => $values->count(),
            'p50_ms' => $this->percentile($values, 50),
            'p95_ms' => $this->percentile($values, 95),
            'p99_ms' => $this->percentile($values, 99),
        ];
    }

    private function percentile(Collection $values, int $percentile): ?int
    {
        if ($values->isEmpty()) {
            return null;
        }

        $index = (int) ceil(($percentile / 100) * $values->count()) - 1;

        return (int) $values->get(max(0, $index));
    }
}
