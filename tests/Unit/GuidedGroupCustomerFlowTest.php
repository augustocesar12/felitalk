<?php

namespace Tests\Unit;

use App\Services\Scheduling\GuidedGroupCustomerFlow;
use Tests\TestCase;

final class GuidedGroupCustomerFlowTest extends TestCase
{
    public function test_offer_displays_exact_confirmation_code_and_all_services(): void
    {
        $offer = ['code' => 'AB1234CD', 'items' => [
            ['beneficiary' => 'Você', 'service_name' => 'Corte', 'professional_name' => 'A', 'starts_at' => '2026-12-06T12:00:00Z', 'expected_price' => '50.00'],
            ['beneficiary' => 'Pai', 'service_name' => 'Barba', 'professional_name' => 'B', 'starts_at' => '2026-12-06T12:30:00Z', 'expected_price' => '30.00'],
        ]];
        $text = (new GuidedGroupCustomerFlow)->offerText($offer, 'America/Sao_Paulo');
        $this->assertStringContainsString('CONFIRMAR GRUPO AB1234CD', $text);
        $this->assertStringContainsString('06/12/2026 09:00', $text);
        $this->assertStringContainsString('06/12/2026 09:30', $text);
        $this->assertStringContainsString('ainda não reservados', $text);
    }
}
