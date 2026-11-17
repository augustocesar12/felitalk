<?php

namespace Tests\Unit;

use App\Models\ConversationMessage;
use App\Services\Messaging\CanonicalMessageType;
use App\Services\Messaging\HumanPrecedencePolicy;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use Tests\TestCase;

class AppointmentConfirmationIntentTest extends TestCase
{
    public function test_only_verified_erpro_confirmation_can_pass_human_precedence(): void
    {
        $confirmed = $this->intent('appointment.confirmed', '15');
        $prompt = $this->intent('appointment.prompt', '15');
        $missingId = $this->intent('appointment.confirmed', '0');

        $this->assertTrue($confirmed->hasVerifiedTransactionalPurpose());
        $this->assertFalse((new HumanPrecedencePolicy)->appliesTo($confirmed));
        $this->assertFalse($prompt->hasVerifiedTransactionalPurpose());
        $this->assertTrue((new HumanPrecedencePolicy)->appliesTo($prompt));
        $this->assertFalse($missingId->hasVerifiedTransactionalPurpose());
    }

    public function test_suppressed_message_displays_its_actual_reason(): void
    {
        $message = new ConversationMessage;
        $message->status = 'suppressed';
        $message->governor_reason_code = 'human_precedence';
        $this->assertSame('Não enviada: atendimento humano ativo', $message->displayStatusLabel());

        $message->governor_reason_code = 'duplicate_within_window';
        $this->assertSame('Não enviada: mensagem repetida', $message->displayStatusLabel());
    }

    private function intent(string $eventType, string $appointmentId): OutboundMessageIntent
    {
        return new OutboundMessageIntent(
            organizationId: 6,
            conversationId: 10,
            whatsappInstanceId: 1,
            messageId: 30,
            destination: '5511000000000',
            messageType: CanonicalMessageType::Text,
            source: OutboundMessageSource::Automation,
            purpose: OutboundMessagePurpose::Transactional,
            priority: OutboundMessagePriority::Normal,
            content: 'Reserva confirmada',
            payload: [
                'legacy_source' => 'erpro_appointment',
                'event_type' => $eventType,
                'appointment_id' => $appointmentId,
            ],
        );
    }
}
