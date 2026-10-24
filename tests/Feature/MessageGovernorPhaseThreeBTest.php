<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\GovernorDecision;
use App\Services\Messaging\GovernorReasonCode;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessageGovernor;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseThreeBTest extends TestCase
{
    use RefreshDatabase;

    private PhaseThreeRecordingProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'event_engine.enabled' => true,
            'message_governor.enabled' => true,
            'message_governor.human_precedence.enabled' => true,
        ]);
        $this->provider = new PhaseThreeRecordingProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
    }

    public function test_bot_message_is_suppressed_after_human_takeover(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Resposta do bot',
            OutboundMessageSource::Bot,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatch($organization, $message);

        $this->assertSame('suppressed', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_high_priority_automation_is_still_eligible_for_deduplication(): void
    {
        [$organization, $conversation] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText($conversation, 'Same high alert', OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation, priority: OutboundMessagePriority::High);
        $second = $intents->createSystemText($conversation, 'Same high alert', OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation, priority: OutboundMessagePriority::High);
        $this->dispatch($organization, $first);
        $this->dispatch($organization, $second);
        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertSame(GovernorReasonCode::DuplicateWithinWindow->value, $second->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_human_and_verified_payment_messages_survive_but_high_priority_automation_does_not(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $intents = app(OutboundIntentService::class);
        $messages = [
            $intents->createHumanText($conversation, $user, 'Resposta humana'),
            $intents->createSystemText($conversation, 'Comprovante', OutboundMessageSource::Automation,
                OutboundMessagePurpose::Transactional, ['source' => 'payment_flow', 'event_type' => 'payment.confirmed']),
            $intents->createSystemText(
                $conversation,
                'Alerta importante',
                OutboundMessageSource::Automation,
                OutboundMessagePurpose::Conversation,
                priority: OutboundMessagePriority::High,
            ),
        ];

        foreach (array_slice($messages, 0, 2) as $message) {
            $this->dispatch($organization, $message);
            $this->assertSame('sent', $message->fresh()->status, $message->fresh()->toJson());
        }
        $this->assertSame('verified_payment_transaction', data_get($messages[1]->fresh()->payload,
            'governor_policy_exemptions.human_precedence'));
        $this->assertSame('human_active', data_get($messages[1]->fresh()->payload, 'governor_automation_state'));
        $this->dispatch($organization, $messages[2]);
        $this->assertSame('suppressed', $messages[2]->fresh()->status);
        $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $messages[2]->fresh()->governor_reason_code);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_payment_flow_prompts_and_unverified_transactional_labels_do_not_bypass_human(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $intents = app(OutboundIntentService::class);
        $messages = [
            $intents->createSystemText($conversation, 'CPF?', OutboundMessageSource::Automation,
                OutboundMessagePurpose::Transactional, ['source' => 'payment_flow', 'event_type' => 'payment.flow.ask_cpf']),
            $intents->createSystemText($conversation, 'Generic transactional', OutboundMessageSource::Automation,
                OutboundMessagePurpose::Transactional),
        ];
        foreach ($messages as $message) {
            $this->dispatch($organization, $message);
            $this->assertSame('suppressed', $message->fresh()->status);
            $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->fresh()->governor_reason_code);
        }
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_informational_system_status_is_suppressed_but_notification_is_allowed(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $intents = app(OutboundIntentService::class);
        $status = $intents->createSystemText(
            $conversation,
            'Ainda estamos processando',
            OutboundMessageSource::System,
            OutboundMessagePurpose::Status,
        );
        $notification = $intents->createSystemText(
            $conversation,
            'Transferido para especialista',
            OutboundMessageSource::System,
            OutboundMessagePurpose::Notification,
        );

        $this->dispatch($organization, $status);
        $this->dispatch($organization, $notification);

        $this->assertSame('suppressed', $status->fresh()->status);
        $this->assertSame('sent', $notification->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_closed_conversation_has_a_distinct_suppression_reason(): void
    {
        [$organization, $conversation] = $this->fixture();
        $conversation->forceFill(['status' => 'closed', 'closed_at' => now()])->save();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Mensagem atrasada',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatch($organization, $message);

        $this->assertSame('suppressed', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::ConversationClosed->value, $message->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_feature_flag_off_preserves_previous_delivery_behavior(): void
    {
        config(['message_governor.human_precedence.enabled' => false]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Resposta do bot',
            OutboundMessageSource::Bot,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatch($organization, $message);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_global_governor_flag_is_the_master_switch_for_human_precedence(): void
    {
        config([
            'message_governor.enabled' => false,
            'message_governor.human_precedence.enabled' => true,
        ]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Bot com master switch desligado',
            OutboundMessageSource::Bot,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatch($organization, $message);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::GovernorDisabled->value, $message->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_human_precedence_shadow_observes_takeover_without_suppressing(): void
    {
        config([
            'message_governor.enabled' => false,
            'message_governor.shadow_enabled' => true,
            'message_governor.human_precedence.enabled' => true,
        ]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->takeOver($conversation, $user);
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Bot observado durante takeover',
            OutboundMessageSource::Bot,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatch($organization, $message);

        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::ShadowWouldSuppress->value, $message->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_handoff_between_initial_evaluation_and_provider_call_is_revalidated(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Automacao ja enfileirada',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $this->app->instance(MessageGovernor::class, new class($conversation, $user) implements MessageGovernor
        {
            public function __construct(private Conversation $conversation, private User $user) {}

            public function evaluate(OutboundMessageIntent $intent): GovernorDecision
            {
                $this->conversation->forceFill([
                    'assigned_user_id' => $this->user->id,
                    'assigned_at' => now(),
                    'status' => 'open',
                ])->save();
                $this->conversation->events()->create([
                    'organization_id' => $this->conversation->organization_id,
                    'department_id' => $this->conversation->current_department_id,
                    'user_id' => $this->user->id,
                    'event_type' => 'conversation.assigned',
                    'description' => 'Assumida durante o dispatch.',
                    'to_user_id' => $this->user->id,
                ]);

                return GovernorDecision::allow(GovernorReasonCode::PassThrough, 'test-initial-evaluation');
            }
        });

        $this->dispatch($organization, $message);

        $message->refresh();
        $this->assertSame('suppressed', $message->status);
        $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->governor_reason_code);
        $this->assertSame(1, $message->send_attempts);
        $this->assertCount(0, $this->provider->sent);
    }

    private function takeOver(Conversation $conversation, User $user): void
    {
        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
        ])->save();
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $user->id,
            'event_type' => 'conversation.assigned',
            'description' => 'Assumida.',
            'to_user_id' => $user->id,
        ]);
    }

    private function dispatch(Organization $organization, ConversationMessage $message): void
    {
        app(TenantContext::class)->run(
            $organization->id,
            fn () => app(OutboundDispatchService::class)->dispatch($message),
        );
    }

    private function fixture(): array
    {
        $organization = Organization::create(['name' => 'Empresa', 'is_active' => true, 'plan' => 'pro']);
        $department = Department::create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'main-'.$organization->id,
            'is_default' => true,
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'test-'.$organization->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        GovernorScopeFixture::enableAll($organization, $instance);
        $contact = Contact::create([
            'organization_id' => $organization->id,
            'name' => 'Cliente',
            'phone' => '5511999990001',
            'is_active' => true,
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'origin' => 'whatsapp',
            'status' => 'waiting',
            'opened_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        return [$organization, $conversation, $user];
    }
}

final class PhaseThreeRecordingProvider implements MessagingProvider
{
    /** @var list<OutboundMessageDTO> */
    public array $sent = [];

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        throw new RuntimeException('Not used.');
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $this->sent[] = $message;

        return new ProviderMessageResult(true, 200, 'provider-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
