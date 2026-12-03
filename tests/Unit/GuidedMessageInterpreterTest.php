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
        $this->assertTrue($interpreter->isSchedulingRequest(
            'Bom dia, tudo bem? Quero cortar o cabelo e fazer a barba na segunda de tarde.',
        ));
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

    public function test_date_prompt_accepts_bare_day_short_date_and_weekdays(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $received = CarbonImmutable::parse('2026-12-02 12:00', 'America/Sao_Paulo');

        $this->assertSame('2026-12-03', $interpreter->dateAnswer('3', $received));
        $this->assertSame('2026-12-02', $interpreter->dateAnswer('02/12', $received));
        $this->assertSame('2026-12-03', $interpreter->dateAnswer('quinta', $received));
        $this->assertSame('2026-12-03', $interpreter->dateAnswer('quinta-feira', $received));
        $this->assertSame('2026-12-07', $interpreter->dateAnswer('segunda', $received));
        $this->assertSame('2026-12-07', $interpreter->dateAnswer('próxima segunda', $received));
        $this->assertSame('2026-12-07', $interpreter->dateAnswer('segunda que vem', $received));
        $this->assertSame('2026-12-07', $interpreter->dateAnswer('dia 07', $received));
        $this->assertSame('2027-01-03', $interpreter->dateAnswer(
            '3',
            CarbonImmutable::parse('2026-12-10 12:00', 'America/Sao_Paulo'),
        ));
    }

    public function test_period_filters_available_slots(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $slots = [['time' => '09:30'], ['time' => '15:30'], ['time' => '19:00']];

        $this->assertSame([['time' => '15:30']], $interpreter->slotsForPeriod($slots, 'afternoon'));
        $this->assertSame(
            [['time' => '15:30']],
            $interpreter->slotsForPreference($slots, 'afternoon', '14:00', 'after'),
        );
        $this->assertSame(
            [['time' => '09:30']],
            $interpreter->slotsForPreference($slots, 'morning', '10:00', 'before'),
        );
    }

    public function test_identifies_the_most_specific_catalog_service_without_guessing(): void
    {
        $interpreter = new GuidedMessageInterpreter;
        $services = [
            ['id' => 1, 'name' => 'Corte'],
            ['id' => 2, 'name' => 'Barba'],
            ['id' => 3, 'name' => 'Corte + barba'],
            ['id' => 4, 'name' => 'Corte feminino'],
        ];

        $this->assertSame($services[2], $interpreter->service(
            'Boa tarde! Queria cortar o cabelo e fazer a barba amanhã de tarde.', $services,
        ));
        $this->assertSame($services[0], $interpreter->service('Quero cortar o cabelo amanhã', $services));
        $this->assertNull($interpreter->service('Tem horário amanhã?', $services));
        $this->assertNull($interpreter->service('Quero corte feminino ou corte masculino', [
            ['id' => 4, 'name' => 'Corte feminino'], ['id' => 5, 'name' => 'Corte masculino'],
        ]));
        $this->assertNull($interpreter->service('Quero fazer corte e barba', array_slice($services, 0, 2)));
    }
}
