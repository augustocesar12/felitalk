<?php

namespace Tests\Unit;

use App\Services\Scheduling\GuidedGroupIntake;
use App\Services\Scheduling\GuidedMessageInterpreter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class GuidedGroupIntakeTest extends TestCase
{
    public function test_separate_dates_and_services_are_collected_independently(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 10, 'name' => 'Corte'], ['id' => 11, 'name' => 'Barba']];
        $state = $intake->start('Quero marcar corte para mim e para minha mãe', $catalog, 42);
        $this->assertNotNull($state);
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Não, dias diferentes', $now);
        $intake->advance($state, 'Sim', $now);
        $intake->advance($state, 'amanhã', $now);
        $intake->advance($state, 'Barba', $now);
        $result = $intake->advance($state, 'depois de amanhã', $now);
        $this->assertTrue($result['handoff']);
        $this->assertSame(['2026-12-05', '2026-12-06'], array_column($state['group']['requests'], 'date'));
        $this->assertSame([10], array_column($state['group']['requests'][0]['services'], 'id'));
        $this->assertSame([11], array_column($state['group']['requests'][1]['services'], 'id'));
    }

    public function test_service_rejection_with_comma_selects_replacement_only_for_current_beneficiary(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 10, 'name' => 'Cabelo'], ['id' => 11, 'name' => 'Barba']];
        $now = CarbonImmutable::parse('2026-12-11 09:00:00', 'America/Sao_Paulo');
        foreach (['Não, barba', 'não, só barba', 'Não: barba', 'Não; barba'] as $answer) {
            $state = $intake->start('Quero marcar cabelo para mim e para meu pai', $catalog, 42);
            $this->assertNotNull($state);
            $intake->advance($state, 'Dias diferentes', $now);
            $turn = $intake->advance($state, $answer, $now);
            $this->assertFalse($turn['handoff'], $answer);
            $this->assertSame('individual_date', $state['group']['step'], $answer);
            $this->assertSame([11], array_column($state['group']['requests'][0]['services'], 'id'), $answer);
            $this->assertSame([], $state['group']['requests'][1]['services'], $answer);
            $this->assertSame([10], array_column($state['group']['requests'][1]['suggested_services'], 'id'), $answer);
        }
    }

    public function test_service_rejection_preserves_unknown_parts_and_multiple_services(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 10, 'name' => 'Cabelo'], ['id' => 11, 'name' => 'Barba']];
        $now = CarbonImmutable::parse('2026-12-11 09:00:00', 'America/Sao_Paulo');
        $state = $intake->start('Quero marcar cabelo para mim e para meu pai', $catalog, 42);
        $this->assertNotNull($state);
        $intake->advance($state, 'Dias diferentes', $now);
        foreach (['Não', 'Não,', 'Não, barba e serviço inexistente'] as $answer) {
            $intake->advance($state, $answer, $now);
            $this->assertSame('service', $state['group']['step'], $answer);
            $this->assertSame([], $state['group']['requests'][0]['services'], $answer);
        }
        $intake->advance($state, 'Não, cabelo e barba', $now);
        $this->assertSame('individual_date', $state['group']['step']);
        $this->assertSame([10, 11], array_column($state['group']['requests'][0]['services'], 'id'));
    }

    public function test_single_person_with_multiple_services_and_unrecognized_part(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 10, 'name' => 'Corte'], ['id' => 11, 'name' => 'Barba']];
        $state = $intake->start('Quero agendar corte e barba', $catalog, 42);
        $this->assertNotNull($state);
        $this->assertCount(1, $state['group']['requests']);
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'amanhã', $now);
        $intake->advance($state, 'Corte e serviço inexistente', $now);
        $this->assertSame([], $state['group']['requests'][0]['services']);
        $result = $intake->advance($state, 'Sim', $now);
        $this->assertTrue($result['handoff']);
        $this->assertSame([10, 11], array_column($state['group']['requests'][0]['services'], 'id'));
    }

    public function test_ambiguous_group_and_date_are_not_silently_truncated(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 10, 'name' => 'Corte']];
        $text = 'Quero marcar corte para mim e para meu pai e minha mãe';
        $this->assertTrue($intake->explicitGroup($text));
        $this->assertNull($intake->start($text, $catalog, 42));

        $state = $intake->start('Quero marcar corte para mim e para meu pai', $catalog, 42);
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Sim, sábado ou domingo', $now);
        $this->assertSame('shared_date', $state['group']['step']);
        $this->assertNull($state['group']['shared_date']);
    }

    public function test_quantity_creates_draft_without_catalog_or_known_beneficiaries(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        foreach (['dois cortes' => 2, 'duas reservas' => 2, 'três agendamentos' => 3, 'quatro horários' => 4, 'cinco cortes' => 5] as $phrase => $quantity) {
            $state = $intake->start('Quero marcar '.$phrase, [], 42);
            $this->assertNotNull($state, $phrase);
            $this->assertCount($quantity, $state['group']['requests']);
            $this->assertSame('same_day', $state['group']['step']);
            $this->assertSame('unspecified', $state['group']['requests'][0]['beneficiary']['type']);
            $this->assertSame([], $state['group']['requests'][0]['services']);
        }
    }

    public function test_optional_identity_step_collects_name_without_assigning_customer_id(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $state = $intake->start('Quero marcar corte para mim e para meu pai', [['id' => 10, 'name' => 'Corte']], 42);
        $this->assertNotNull($state);
        $state['group']['collect_beneficiary_names'] = true;
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Sim, amanhã', $now);
        $intake->advance($state, 'Sim', $now);
        $turn = $intake->advance($state, 'Sim', $now);
        $this->assertFalse($turn['handoff']);
        $this->assertSame('beneficiary_name', $state['group']['step']);
        $turn = $intake->advance($state, 'Carlos Silva', $now);
        $this->assertTrue($turn['handoff']);
        $this->assertSame('Carlos Silva', $state['group']['requests'][1]['beneficiary']['declared_name']);
        $this->assertArrayNotHasKey('identity', $state['group']['requests'][1]);
        $this->assertStringContainsString('Carlos Silva:', $turn['reply']);
    }

    public function test_targeted_date_edit_does_not_change_other_beneficiary(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $state = $intake->start('Quero marcar corte para mim e para meu pai', [['id' => 10, 'name' => 'Corte']], 42);
        $this->assertNotNull($state);
        $state['group']['dynamic_edits_enabled'] = true;
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Sim, amanhã', $now);
        $intake->advance($state, 'Sim', $now);
        $intake->advance($state, 'Alterar meu pai para domingo', $now);
        $this->assertSame('2026-12-05', $state['group']['requests'][0]['date']);
        $this->assertSame('2026-12-06', $state['group']['requests'][1]['date']);
        $turn = $intake->advance($state, 'Sim', $now);
        $this->assertTrue($turn['handoff']);
        $this->assertSame('2026-12-06', $state['group']['requests'][1]['date']);
    }

    public function test_group_collects_explicit_relationship_before_handoff_when_enabled(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $state = $intake->start('Quero marcar corte para mim e para meu pai', [['id' => 10, 'name' => 'Corte']], 42);
        $this->assertNotNull($state);
        $state['group']['collect_relationship'] = true;
        $now = CarbonImmutable::parse('2026-12-04 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Sim, amanhã', $now);
        $intake->advance($state, 'Sim', $now);
        $turn = $intake->advance($state, 'Sim', $now);
        $this->assertFalse($turn['handoff']);
        $this->assertSame('relationship', $state['group']['step']);
        $turn = $intake->advance($state, 'Um depois do outro', $now);
        $this->assertTrue($turn['handoff']);
        $this->assertSame('consecutive', $state['group']['time_relationship']);
    }

    public function test_cancelled_draft_does_not_request_handoff(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $state = $intake->start('Quero marcar dois cortes', [], 42);
        $this->assertNotNull($state);
        $result = $intake->advance($state, 'Cancelar', CarbonImmutable::now());
        $this->assertFalse($result['handoff']);
        $this->assertSame('cancelled', $state['group']['status']);
        $this->assertSame('idle', $state['stage']);
    }

    public function test_generic_service_answer_repeats_catalog_instead_of_selecting(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => 5, 'name' => 'Serviço 1'], ['id' => 9, 'name' => 'Serviço 2']];
        $state = $intake->start('Quero marcar para mim e para meu filho', $catalog, 42);
        $this->assertNotNull($state);
        $now = CarbonImmutable::parse('2026-12-17 09:00:00', 'America/Sao_Paulo');
        $turn = $intake->advance($state, 'Não, dias diferentes', $now);
        $this->assertStringContainsString('1. Serviço 1', $turn['reply']);
        $this->assertStringContainsString('2. Serviço 2', $turn['reply']);

        $turn = $intake->advance($state, 'serviço', $now);
        $this->assertStringContainsString('1. Serviço 1', $turn['reply']);
        $this->assertSame('service', $state['group']['step']);
        $this->assertSame([], $state['group']['requests'][0]['services']);

        $turn = $intake->advance($state, '1', $now);
        $this->assertSame('individual_date', $state['group']['step']);
        $this->assertSame([5], array_column($state['group']['requests'][0]['services'], 'id'));
        $this->assertSame([], $state['group']['requests'][1]['services']);
    }

    public function test_numbered_choices_are_atomic_and_limited_to_displayed_catalog(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = array_map(fn (int $id) => ['id' => $id + 100, 'name' => 'Serviço '.$id], range(1, 13));
        $state = $intake->start('Quero marcar para mim e para meu filho', $catalog, 42);
        $this->assertNotNull($state);
        $now = CarbonImmutable::parse('2026-12-17 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Não, dias diferentes', $now);
        foreach (['13', '1, 99', '1, 1', '1, 2, 3, 4, 5, 6'] as $invalid) {
            $turn = $intake->advance($state, $invalid, $now, [['id' => 101, 'name' => 'Serviço 1']]);
            $this->assertSame([], $state['group']['requests'][0]['services'], $invalid);
            $this->assertSame('service', $state['group']['step'], $invalid);
            $this->assertStringContainsString('12. Serviço 12', $turn['reply']);
            $this->assertStringNotContainsString('13. Serviço 13', $turn['reply']);
        }

        $intake->advance($state, '1, 2', $now);
        $this->assertSame([101, 102], array_column($state['group']['requests'][0]['services'], 'id'));
        $this->assertSame([], $state['group']['requests'][1]['services']);
    }
}
