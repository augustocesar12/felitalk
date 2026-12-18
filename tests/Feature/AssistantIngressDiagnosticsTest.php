<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantIngressDiagnostics;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class AssistantIngressDiagnosticsTest extends TestCase
{
    public function test_summary_contains_only_shape_information(): void
    {
        $summary = AssistantIngressDiagnostics::envelopeSummary([
            'event' => 'Message',
            'instanceToken' => 'secret-token',
            'data' => [
                'Info' => ['ID' => 'secret-id', 'Chat' => '120363123456789@g.us',
                    'Sender' => '5511999999999@s.whatsapp.net', 'IsGroup' => true, 'IsFromMe' => false],
                'Message' => ['conversation' => 'private text'],
            ],
        ]);

        $this->assertTrue($summary['group_jid_valid']);
        $this->assertTrue($summary['sender_valid']);
        $this->assertFalse($summary['from_me']);
        $this->assertStringNotContainsString('secret-token', json_encode($summary));
        $this->assertStringNotContainsString('5511999999999', json_encode($summary));
        $this->assertStringNotContainsString('private text', json_encode($summary));
    }

    public function test_logging_is_opt_in(): void
    {
        config(['assistant.ingress_diagnostics' => false]);
        Log::shouldReceive('info')->never();
        AssistantIngressDiagnostics::rejected(1, 'sender_not_authorized');
    }

    public function test_enabled_diagnostics_log_the_reason(): void
    {
        config(['assistant.ingress_diagnostics' => true]);
        Log::shouldReceive('info')->once()->with('Assistant webhook event discarded.', [
            'channel_id' => 1, 'reason' => 'sender_not_authorized', 'details' => [],
        ]);
        AssistantIngressDiagnostics::rejected(1, 'sender_not_authorized');
    }
}
