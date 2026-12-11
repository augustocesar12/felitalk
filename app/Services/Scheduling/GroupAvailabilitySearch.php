<?php

namespace App\Services\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Shared bounded read-only availability search for assisted and automated offers. */
final class GroupAvailabilitySearch
{
    private readonly GroupSlotPlanner $planner;

    public function __construct(GroupSlotPlanner $planner)
    {
        $this->planner = $planner;
    }

    /**
     * @param  callable(string, array): array  $get  Tenant-scoped, authorized ERPRO reader.
     * @return array{offers: array, limited: bool}
     */
    public function search(array $jobs, string $relationship, callable $get, int $maxCalls = 24): array
    {
        abort_unless(count($jobs) >= 2 && count($jobs) <= 12
            && in_array($relationship, ['independent', 'consecutive', 'simultaneous'], true)
            && $maxCalls >= 1 && $maxCalls <= 24, 422);
        if ($relationship === 'simultaneous') {
            abort_unless(count(array_unique(array_column($jobs, 'customer_id'))) === count($jobs), 422, 'Para atendimento simultâneo, escolha um serviço por beneficiário.');
        }

        $cache = [];
        $calls = 0;
        $limited = false;
        $candidates = [];
        foreach ($jobs as $job) {
            $choices = [];
            $serviceKey = 'p:'.$job['service_id'];
            if (array_key_exists($serviceKey, $cache) === false) {
                $calls += 1;
                abort_if($calls > $maxCalls, 422, 'Consulta de grupo excedeu o limite; divida as solicitações.');
                $cache[$serviceKey] = $get('professionals', ['service_id' => $job['service_id']])['data'] ?? [];
            }
            $professionals = $cache[$serviceKey];
            $limited = $limited || count($professionals) > 4;
            foreach (array_slice($professionals, 0, 4) as $professional) {
                $professionalId = (int) $professional['id'];
                $key = implode(':', ['a', $job['service_id'], $professionalId, $job['date']]);
                if (array_key_exists($key, $cache) === false) {
                    $calls += 1;
                    abort_if($calls > $maxCalls, 422, 'Consulta de grupo excedeu o limite; divida as solicitações.');
                    $cache[$key] = $get('availability', ['service_id' => $job['service_id'], 'professional_id' => $professionalId, 'date' => $job['date']]);
                }
                $availability = $cache[$key];
                $duration = (int) data_get($availability, 'quote.duration_minutes');
                $price = data_get($availability, 'quote.price');
                if ($duration < 1 || $duration > 480 || is_numeric($price) === false || $price < 0) {
                    continue;
                }
                $slots = $availability['data'] ?? [];
                $limited = $limited || count($slots) > 40;
                foreach (array_slice($slots, 0, 40) as $slot) {
                    $start = CarbonImmutable::parse($slot['starts_at']);
                    if ($start->isPast()) {
                        continue;
                    }
                    $choices[] = $job + [
                        'professional_id' => $professionalId, 'professional_name' => $professional['name'],
                        'starts_at' => $start->toIso8601String(), 'start' => $start->timestamp, 'end' => $start->addMinutes($duration)->timestamp,
                        'expected_duration' => $duration, 'expected_price' => (string) $price,
                    ];
                }
            }
            usort($choices, fn (array $a, array $b) => $a['start'] <=> $b['start']);
            $candidates[] = $choices;
        }
        $search = $this->planner->combine($candidates, $relationship);
        $offers = array_map(fn (array $items) => ['id' => (string) Str::uuid(), 'items' => $items], $search['plans']);

        return ['offers' => $offers, 'limited' => $limited || $search['limited']];
    }
}
