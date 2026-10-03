<?php

namespace App\Services;

use App\Models\Department;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Storage\StorageQuotaService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class CustomerUsageMetricsService
{
    public function __construct(private readonly StorageQuotaService $storageQuota) {}

    /** @return array{key:string,label:string,start:Carbon,end:Carbon} */
    public function period(string $period): array
    {
        $end = now();
        [$key, $label, $start] = match ($period) {
            '7d' => ['7d', 'Últimos 7 dias', $end->copy()->subDays(6)->startOfDay()],
            '90d' => ['90d', 'Últimos 90 dias', $end->copy()->subDays(89)->startOfDay()],
            'current_month' => ['current_month', 'Mês atual', $end->copy()->startOfMonth()],
            default => ['30d', 'Últimos 30 dias', $end->copy()->subDays(29)->startOfDay()],
        };

        return compact('key', 'label', 'start', 'end');
    }

    /**
     * The canonical timestamp is received_at (fallback created_at) for inbound
     * and sent_at (fallback created_at) for outbound messages.
     *
     * @param  array{key:string,label:string,start:Carbon,end:Carbon}  $period
     * @return array{sent:int,received:int,total:int,points:list<array{date:string,label:string,sent:int,received:int}>,max:int}
     */
    public function messages(int $organizationId, array $period): array
    {
        $occurredAt = "CASE WHEN direction = 'inbound' THEN COALESCE(received_at, created_at) WHEN direction = 'outbound' THEN COALESCE(sent_at, created_at) ELSE created_at END";

        $rows = DB::table('conversation_messages')
            ->where('organization_id', $organizationId)
            ->whereIn('direction', ['inbound', 'outbound'])
            ->whereRaw("{$occurredAt} BETWEEN ? AND ?", [$period['start'], $period['end']])
            ->selectRaw("DATE({$occurredAt}) AS usage_date, direction, COUNT(*) AS aggregate")
            ->groupByRaw("DATE({$occurredAt}), direction")
            ->orderBy('usage_date')
            ->get();

        $byDate = $rows->groupBy('usage_date');
        $points = [];
        $cursor = $period['start']->copy()->startOfDay();
        $lastDay = $period['end']->copy()->startOfDay();

        while ($cursor->lte($lastDay)) {
            $dayRows = $byDate->get($cursor->toDateString(), collect())->keyBy('direction');
            $points[] = [
                'date' => $cursor->toDateString(),
                'label' => $cursor->format('d/m'),
                'sent' => (int) ($dayRows->get('outbound')->aggregate ?? 0),
                'received' => (int) ($dayRows->get('inbound')->aggregate ?? 0),
            ];
            $cursor->addDay();
        }

        $sent = (int) $rows->where('direction', 'outbound')->sum('aggregate');
        $received = (int) $rows->where('direction', 'inbound')->sum('aggregate');

        return [
            'sent' => $sent,
            'received' => $received,
            'total' => $sent + $received,
            'points' => $points,
            'max' => max(1, (int) collect($points)->max(fn (array $point) => max($point['sent'], $point['received']))),
        ];
    }

    /** @return array{users:array{used:int},departments:array{used:int},channels:array{used:int,connected:int,attention:int,disabled:int}} */
    public function currentUsage(int $organizationId): array
    {
        $channelCounts = WhatsappInstance::query()
            ->where('organization_id', $organizationId)
            ->selectRaw("SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS used, SUM(CASE WHEN is_active = 1 AND status = 'connected' THEN 1 ELSE 0 END) AS connected, SUM(CASE WHEN is_active = 1 AND status != 'connected' THEN 1 ELSE 0 END) AS attention, SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS disabled")
            ->first();

        return [
            'users' => ['used' => User::query()->where('organization_id', $organizationId)->where('is_active', true)->count()],
            'departments' => ['used' => Department::query()->where('organization_id', $organizationId)->where('is_active', true)->count()],
            'channels' => [
                'used' => (int) ($channelCounts?->used ?? 0),
                'connected' => (int) ($channelCounts?->connected ?? 0),
                'attention' => (int) ($channelCounts?->attention ?? 0),
                'disabled' => (int) ($channelCounts?->disabled ?? 0),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function storage(int $organizationId): array
    {
        return $this->storageQuota->snapshot($organizationId);
    }

    /**
     * @param  array{key:string,label:string,start:Carbon,end:Carbon}  $period
     * @return array{calls:int,input_tokens:int,output_tokens:int,total_tokens:int,estimated_cost_usd:float,has_unpriced_usage:bool,by_feature:list<array{key:string,label:string,calls:int,total_tokens:int,estimated_cost_usd:float}>,by_model:list<array{model:string,calls:int,total_tokens:int,estimated_cost_usd:float}>}
     */
    public function aiUsage(int $organizationId, array $period): array
    {
        $base = DB::table('api_usage_logs')
            ->where('organization_id', $organizationId)
            ->whereBetween('created_at', [$period['start'], $period['end']]);

        $summary = $this->aiSummary($organizationId, $period);
        $featureRows = (clone $base)
            ->selectRaw('feature, COUNT(*) AS calls, COALESCE(SUM(total_tokens), 0) AS total_tokens, COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd')
            ->groupBy('feature')->orderByDesc('calls')->get();
        $modelRows = (clone $base)
            ->selectRaw("COALESCE(NULLIF(model, ''), 'Não informado') AS usage_model, COUNT(*) AS calls, COALESCE(SUM(total_tokens), 0) AS total_tokens, COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd")
            ->groupByRaw("COALESCE(NULLIF(model, ''), 'Não informado')")
            ->orderByDesc('calls')->get();

        return [
            ...$summary,
            'by_feature' => $this->featureBreakdown($featureRows),
            'by_model' => $modelRows->map(fn (object $row): array => [
                'model' => (string) $row->usage_model,
                'calls' => (int) $row->calls,
                'total_tokens' => (int) $row->total_tokens,
                'estimated_cost_usd' => (float) $row->estimated_cost_usd,
            ])->values()->all(),
        ];
    }

    /**
     * Lightweight AI aggregate for surfaces that do not need breakdowns.
     *
     * @param  array{key:string,label:string,start:Carbon,end:Carbon}  $period
     * @return array{calls:int,input_tokens:int,output_tokens:int,total_tokens:int,estimated_cost_usd:float,has_unpriced_usage:bool}
     */
    public function aiSummary(int $organizationId, array $period): array
    {
        $summary = DB::table('api_usage_logs')
            ->where('organization_id', $organizationId)
            ->whereBetween('created_at', [$period['start'], $period['end']])
            ->selectRaw('COUNT(*) AS calls, COALESCE(SUM(input_tokens), 0) AS input_tokens, COALESCE(SUM(output_tokens), 0) AS output_tokens, COALESCE(SUM(total_tokens), 0) AS total_tokens, COALESCE(SUM(estimated_cost_usd), 0) AS estimated_cost_usd, SUM(CASE WHEN total_tokens > 0 AND estimated_cost_usd <= 0 THEN 1 ELSE 0 END) AS unpriced_calls')
            ->first();

        return [
            'calls' => (int) ($summary?->calls ?? 0),
            'input_tokens' => (int) ($summary?->input_tokens ?? 0),
            'output_tokens' => (int) ($summary?->output_tokens ?? 0),
            'total_tokens' => (int) ($summary?->total_tokens ?? 0),
            'estimated_cost_usd' => (float) ($summary?->estimated_cost_usd ?? 0),
            'has_unpriced_usage' => (int) ($summary?->unpriced_calls ?? 0) > 0,
        ];
    }

    /** @param Collection<int, object> $rows */
    private function featureBreakdown(Collection $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $key = $this->featureGroup((string) $row->feature);
            $grouped[$key] ??= ['key' => $key, 'label' => $this->featureLabel($key), 'calls' => 0, 'total_tokens' => 0, 'estimated_cost_usd' => 0.0];
            $grouped[$key]['calls'] += (int) $row->calls;
            $grouped[$key]['total_tokens'] += (int) $row->total_tokens;
            $grouped[$key]['estimated_cost_usd'] += (float) $row->estimated_cost_usd;
        }

        return collect($grouped)->sortByDesc('calls')->values()->all();
    }

    private function featureGroup(string $feature): string
    {
        return match ($feature) {
            'ai_summary', 'ai_summary_test' => 'summary',
            'ai_intent' => 'intent',
            'ai_topic' => 'topic',
            'ai_reply' => 'reply',
            'ai_opportunity' => 'opportunity',
            'sale_context_analysis' => 'sale_context',
            'attachment_ocr' => 'ocr',
            'audio_transcription' => 'transcription',
            default => 'other',
        };
    }

    private function featureLabel(string $feature): string
    {
        return match ($feature) {
            'summary' => 'Resumo',
            'intent' => 'Intenção',
            'topic' => 'Tópico',
            'reply' => 'Sugestão de resposta',
            'opportunity' => 'Oportunidade',
            'sale_context' => 'Contexto de venda',
            'ocr' => 'OCR',
            'transcription' => 'Transcrição',
            default => 'Outros',
        };
    }
}
