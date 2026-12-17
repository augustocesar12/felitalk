<?php

namespace Tests\Unit;

use App\Services\Scheduling\GuidedCatalogSuggestions;
use App\Services\Scheduling\GuidedGroupIntake;
use App\Services\Scheduling\GuidedMessageInterpreter;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class GuidedCatalogSuggestionsTest extends TestCase
{
    public function test_catalog_is_bounded_and_uses_only_public_fields(): void
    {
        $catalog = [['id' => 5, 'name' => 'Design de sobrancelha', 'description' => 'Modelagem', 'secret' => 'hidden']];
        $this->assertSame([['id' => '5', 'name' => 'Design de sobrancelha', 'description' => 'Modelagem']], GuidedCatalogSuggestions::context($catalog));
        $this->assertSame([], GuidedCatalogSuggestions::context(array_fill(0, 151, $catalog[0])));
        $this->assertFalse(GuidedCatalogSuggestions::enabled([]));
        $this->assertTrue(GuidedCatalogSuggestions::enabled(['services_automation' => ['ai_catalog_enabled' => true]]));
    }

    public function test_invalid_duplicate_or_other_tenant_ids_do_not_partially_resolve(): void
    {
        $catalog = [['id' => 5, 'name' => 'Design de sobrancelha'], ['id' => 9, 'name' => 'Manicure']];
        $this->assertSame([['id' => '5', 'name' => 'Design de sobrancelha']], GuidedCatalogSuggestions::resolve($catalog, ['5']));
        foreach ([['5', '999'], ['5', '5'], ['999'], [5], []] as $ids) {
            $this->assertSame([], GuidedCatalogSuggestions::resolve($catalog, $ids));
        }
        $this->assertSame([], GuidedCatalogSuggestions::resolve($catalog, ['5', '9'], 1));
        $this->assertSame([], GuidedCatalogSuggestions::resolve([$catalog[0], $catalog[0]], ['5']));
    }

    public function test_group_suggestion_requires_confirmation_and_affects_only_active_beneficiary(): void
    {
        $intake = new GuidedGroupIntake(new GuidedMessageInterpreter);
        $catalog = [['id' => '5', 'name' => 'Design de sobrancelha']];
        $state = $intake->start('Quero marcar para mim e para meu filho', $catalog, 42);
        $this->assertNotNull($state);
        $now = CarbonImmutable::parse('2026-12-17 09:00:00', 'America/Sao_Paulo');
        $intake->advance($state, 'Sim, amanhã', $now);
        $turn = $intake->advance($state, 'Arrumar a parte acima dos olhos', $now, GuidedCatalogSuggestions::resolve($catalog, ['5']));
        $this->assertStringContainsString('Design de sobrancelha', $turn['reply']);
        $this->assertSame('service', $state['group']['step']);
        $this->assertSame([], $state['group']['requests'][0]['services']);
        $this->assertSame([], $state['group']['requests'][1]['services']);
        $intake->advance($state, 'Sim', $now);
        $this->assertSame(['5'], array_column($state['group']['requests'][0]['services'], 'id'));
        $this->assertSame([], $state['group']['requests'][1]['services']);
    }
}
