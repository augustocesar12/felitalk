<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\DispatchSafetyRevalidator;
use App\Services\Messaging\GovernorDecisionRecorder;
use App\Services\Messaging\GovernorDecisionType;
use App\Services\Messaging\GovernorReasonCode;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\PendingAutomationCancellationService;
use App\Services\Messaging\ProviderMessageResult;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseThreeCTest extends TestCase
{
    use RefreshDatabase;

    private PhaseThreeCancellationProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'event_engine.enabled' => true,
            'message_governor.enabled' => true,
            'message_governor.human_precedence.enabled' => true,
        ]);
        $this->provider = new PhaseThreeCancellationProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
    }

    public function test_takeover_cancels_only_interruptible_pending_automation(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $bot = $intents->createSystemText($conversation, 'Bot', OutboundMessageSource::Bot, OutboundMessagePurpose::Conversation);
        $systemStatus = $intents->createSystemText($conversation, 'Status', OutboundMessageSource::System, OutboundMessagePurpose::Status);
        $human = $intents->createHumanText($conversation, $user, 'Humana');
        $transactional = $intents->createSystemText($conversation, 'Pagamento', OutboundMessageSource::Automation,
            OutboundMessagePurpose::Transactional, ['source' => 'payment_flow', 'event_type' => 'payment.confirmed']);
        $high = $intents->createSystemText(
            $conversation,
            'Urgente',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
            priority: OutboundMessagePriority::High,
        );

        $this->actingAs($user)->post("/conversations/{$conversation->id}/assign")->assertRedirect();

        foreach ([$bot, $systemStatus, $high] as $cancelled) {
            $cancelled->refresh();
            $this->assertSame('suppressed', $cancelled->status);
            $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $cancelled->governor_reason_code);
        }
        foreach ([$human, $transactional] as $preserved) {
            $this->assertSame('pending', $preserved->fresh()->status);
        }
    }

    public function test_high_critical_and_integration_conversation_messages_do_not_bypass_human_takeover(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $messages = [
            $intents->createSystemText($conversation, 'High automation', OutboundMessageSource::Automation,
                OutboundMessagePurpose::Conversation, priority: OutboundMessagePriority::High),
            $intents->createSystemText($conversation, 'Critical automation', OutboundMessageSource::Automation,
                OutboundMessagePurpose::Conversation, priority: OutboundMessagePriority::Critical),
            $intents->createSystemText($conversation, 'Integration reply', OutboundMessageSource::Integration,
                OutboundMessagePurpose::Conversation),
        ];

        $this->takeOver($conversation, $user);
        $this->assertSame(3, app(PendingAutomationCancellationService::class)->cancelForHumanTakeover($conversation));
        foreach ($messages as $message) {
            $this->assertSame('suppressed', $message->fresh()->status);
            $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->fresh()->governor_reason_code);
        }
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_cancellation_wins_before_dispatch_and_provider_is_not_called(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Automacao pendente',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $this->actingAs($user)->post("/conversations/{$conversation->id}/assign");

        $this->dispatch($organization, $message);

        $this->assertSame('suppressed', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_claimed_message_is_not_bulk_cancelled_but_provider_boundary_still_suppresses_it(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Claim antes do handoff',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $message->forceFill(['status' => 'sending', 'send_attempts' => 1])->save();
        $this->takeOver($conversation, $user);

        $this->assertSame(0, app(PendingAutomationCancellationService::class)->cancelForHumanTakeover($conversation));
        $intent = OutboundMessageIntent::fromMessage($message->fresh());
        $decision = app(DispatchSafetyRevalidator::class)->evaluate($intent);
        $this->assertSame(GovernorDecisionType::Suppress, $decision?->type);
        app(GovernorDecisionRecorder::class)->record($message, $intent, $decision);

        $this->assertSame('suppressed', $message->fresh()->status);
        $this->assertSame(GovernorReasonCode::HumanPrecedence->value, $message->fresh()->governor_reason_code);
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

final class PhaseThreeCancellationProvider implements MessagingProvider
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
