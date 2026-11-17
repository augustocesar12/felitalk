<?php

namespace Tests\Unit;

use App\Services\Scheduling\GuidedMessageInterpreter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class GuidedMessageInterpreterTest extends TestCase
{
    public function test_natural_availability_request_and_relative_date(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $received = CarbonImmutable::parse('2026-11-17 09:00', 'America/Sao_Paulo');

        $this->assertTrue($interpreter->isSchedulingRequest('Tem horário disponível pra amanhã de tarde?'));
        $this->assertSame('2026-11-18', $interpreter->date('Tem horário disponível pra amanhã de tarde?', $received));
        $this->assertSame('afternoon', $interpreter->period('amanhã de tarde'));
        $this->assertSame('2026-11-17', $interpreter->date('hoje', $received));
        $this->assertSame('2026-11-19', $interpreter->date('depois de amanhã', $received));
        $this->assertSame('2026-11-20', $interpreter->date('dia 20', $received));
    }

    public function test_day_only_uses_next_valid_month_and_invalid_dates_are_rejected(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $received = CarbonImmutable::parse('2026-11-30 12:00', 'America/Sao_Paulo');

        $this->assertSame('2026-12-20', $interpreter->date('dia 20', $received));
        $this->assertSame('2026-12-31', $interpreter->date('dia 31', $received));
        $this->assertSame('2027-01-02', $interpreter->date('02/01', $received));
        $this->assertNull($interpreter->date('31/02/2027', $received));
        $this->assertNull($interpreter->date('01/11/2026', $received));
    }

    public function test_period_filters_available_slots(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $slots = [['time' => '09:30'], ['time' => '15:30'], ['time' => '19:00']];

        $this->assertSame([['time' => '15:30']], $interpreter->slotsForPeriod($slots, 'afternoon'));
    }
}
