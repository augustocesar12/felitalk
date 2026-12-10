<?php

namespace Tests\Unit;

use App\Services\Scheduling\GuidedGroupSemantics;
use PHPUnit\Framework\TestCase;

final class GuidedGroupSemanticsTest extends TestCase
{
    public function test_literal_group_proposal_rejects_invented_or_duplicate_beneficiaries(): void
    {
        $semantics = new GuidedGroupSemantics;
        $message = 'Quero marcar corte para mim e barba para Carlos';
        $proposal = ['schema_version' => 2, 'requests' => [
            ['beneficiary_query' => 'mim', 'service_queries' => ['corte']],
            ['beneficiary_query' => 'Carlos', 'service_queries' => ['barba']],
        ]];
        $this->assertTrue($semantics->supported($proposal, $message));
        $proposal['requests'][1]['beneficiary_query'] = 'João';
        $this->assertFalse($semantics->supported($proposal, $message));
        $proposal['requests'][1]['beneficiary_query'] = 'mim';
        $this->assertFalse($semantics->supported($proposal, $message));
        $proposal['requests'][1]['beneficiary_query'] = 'Carlos';
        $proposal['requests'][1]['service_queries'] = ['massagem'];
        $this->assertFalse($semantics->supported($proposal, $message));
    }
}
