<?php

namespace Tests\Unit;

use App\Services\Assistant\AssistantEnvelope;
use PHPUnit\Framework\TestCase;

class AssistantEnvelopeTest extends TestCase
{
    public function test_group_and_sender_are_distinct_and_real_mentions_are_required(): void
    {
        $payload = ['event' => 'Message', 'data' => [
            'Info' => ['ID' => 'ABC', 'Chat' => '120363000000000@g.us', 'Sender' => '5511999999999@s.whatsapp.net', 'IsFromMe' => false, 'IsGroup' => true],
            'Message' => ['extendedTextMessage' => ['text' => '@bot resumo', 'contextInfo' => ['mentionedJID' => ['5511888888888@s.whatsapp.net']]]],
        ]];
        $bot = '5511888888888@s.whatsapp.net';
        $event = AssistantEnvelope::parse($payload, $bot);
        $this->assertTrue($event->mentioned);
        $this->assertSame('120363000000000@g.us', $event->chat);
        $this->assertSame('5511999999999@s.whatsapp.net', $event->sender);
        unset($payload['data']['Message']['extendedTextMessage']['contextInfo']);
        $this->assertFalse(AssistantEnvelope::parse($payload, $bot)->mentioned);
        $payload['data']['Info']['IsFromMe'] = true;
        $this->assertNull(AssistantEnvelope::parse($payload, $bot));
    }
}
