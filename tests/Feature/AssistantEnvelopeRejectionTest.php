<?php

namespace Tests\Feature;

use App\Services\Assistant\AssistantEnvelope;
use Tests\TestCase;

final class AssistantEnvelopeRejectionTest extends TestCase
{
    public function test_reports_safe_rejection_reasons_without_changing_authorization(): void
    {
        $payload = [
            'event' => 'Message',
            'data' => [
                'Info' => ['ID' => 'ABC123', 'Chat' => '120363123456789@g.us',
                    'Sender' => '5511999999999@s.whatsapp.net', 'IsFromMe' => false, 'IsGroup' => true],
                'Message' => ['conversation' => 'Teste'],
            ],
        ];
        $bot = '5511888888888@s.whatsapp.net';
        $reason = null;
        $this->assertNotNull(AssistantEnvelope::parse($payload, $bot, $reason));
        $this->assertNull($reason);

        $this->assertNull(AssistantEnvelope::parse($payload, '5511999999999@s.whatsapp.net', $reason));
        $this->assertSame('sender_is_bot', $reason);

        $payload['data']['Message'] = ['unknownMessage' => []];
        $this->assertNull(AssistantEnvelope::parse($payload, $bot, $reason));
        $this->assertSame('unsupported_message_type', $reason);

        $payload['data']['Info']['ID'] = 'invalid id';
        $this->assertNull(AssistantEnvelope::parse($payload, $bot, $reason));
        $this->assertSame('invalid_message_id', $reason);
    }
}
