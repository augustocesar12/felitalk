<?php

namespace Tests\Unit;

use App\Services\Scheduling\GroupAvailabilitySearch;
use App\Services\Scheduling\GroupSlotPlanner;
use Carbon\CarbonImmutable;
use Tests\TestCase;

final class GroupAvailabilitySearchTest extends TestCase
{
    public function test_shared_search_uses_authoritative_quote_and_caches_same_service_date(): void
    {
        $date = CarbonImmutable::now('America/Sao_Paulo')->addDays(2)->format('Y-m-d');
        $jobs = [
            ['request_id' => 'a', 'customer_id' => 50, 'service_id' => 10, 'service_name' => 'Cabelo', 'beneficiary' => 'Você', 'date' => $date],
            ['request_id' => 'b', 'customer_id' => 50, 'service_id' => 10, 'service_name' => 'Cabelo', 'beneficiary' => 'Acompanhante', 'beneficiary_name' => 'Acompanhante', 'date' => $date],
        ];
        $calls = [];
        $get = function (string $path, array $query) use (&$calls, $date): array {
            $calls[] = [$path, $query];

            return $path === 'professionals'
                ? ['data' => [['id' => '20', 'name' => 'Profissional']]]
                : ['quote' => ['duration_minutes' => 30, 'price' => '42.50'], 'data' => [
                    ['starts_at' => $date.'T09:00:00-03:00'],
                    ['starts_at' => $date.'T09:30:00-03:00'],
                ]];
        };
        $search = (new GroupAvailabilitySearch(new GroupSlotPlanner))->search($jobs, 'consecutive', $get);
        $this->assertCount(2, $calls);
        $this->assertCount(1, $search['offers']);
        $items = $search['offers'][0]['items'];
        $this->assertSame(['42.50', '42.50'], array_column($items, 'expected_price'));
        $this->assertSame($items[0]['end'], $items[1]['start']);
        $this->assertSame('Acompanhante', $items[1]['beneficiary_name']);
    }
}
