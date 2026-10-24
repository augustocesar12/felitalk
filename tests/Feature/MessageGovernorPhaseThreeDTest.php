<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\ConversationCooldownKey;
use App\Services\Messaging\GovernorReasonCode;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseThreeDTest extends TestCase
{
    use RefreshDatabase;

    private PhaseThreeCooldownProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'message_governor.enabled' => true,
            'message_governor.human_precedence.enabled' => false,
            'message_governor.cooldown.enabled' => true,
        ]);
        $this->provider = new PhaseThreeCooldownProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
    }

    public function test_second_functional_greeting_inside_window_is_suppressed(): void
    {
        [$organization, $conversation] = $this->fixture();
        $first = $this->automaticMessage($conversation, 'Ola, cliente!', ConversationCooldownKey::InitialGreeting, 300);
        $second = $this->automaticMessage($conversation, 'Bem-vindo ao atendimento!', ConversationCooldownKey::InitialGreeting, 300);

        $this->dispatch($organization, $first);
        $this->dispatch($organization, $second);

        $second->refresh();
        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('suppressed', $second->status);
        $this->assertSame(GovernorReasonCode::CooldownActive->value, $second->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_critical_priority_does_not_bypass_functional_cooldown(): void
    {
        [$organization, $conversation] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $payload = ['cooldown_key' => ConversationCooldownKey::WaitingForAgent->value, 'cooldown_seconds' => 300];
        $first = $intents->createSystemText($conversation, 'Primeiro aviso', OutboundMessageSource::Automation,
            OutboundMessagePurpose::Status, $payload, OutboundMessagePriority::Critical);
        $second = $intents->createSystemText($conversation, 'Outro aviso', OutboundMessageSource::Automation,
            OutboundMessagePurpose::Status, $payload, OutboundMessagePriority::Critical);
        $this->dispatch($organization, $first);
        $this->dispatch($organization, $second);
        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertSame(GovernorReasonCode::CooldownActive->value, $second->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_cooldown_expiration_allows_same_function_again(): void
    {
        Carbon::setTestNow('2026-10-07 10:00:00');
        [$organization, $conversation] = $this->fixture();
        $first = $this->automaticMessage($conversation, 'Primeira', ConversationCooldownKey::WaitingForAgent, 60);
        $this->dispatch($organization, $first);
        Carbon::setTestNow(now()->addSeconds(61));
        $second = $this->automaticMessage($conversation, 'Segunda', ConversationCooldownKey::WaitingForAgent, 60);

        $this->dispatch($organization, $second);

        $this->assertSame('sent', $second->fresh()->status);
        $this->assertCount(2, $this->provider->sent);
        Carbon::setTestNow();
    }

    public function test_different_keys_conversations_and_tenants_are_independent(): void
    {
        [$firstOrganization, $firstConversation] = $this->fixture('Primeira');
        [$secondOrganization, $secondConversation] = $this->fixture('Segunda');
        $differentKey = $this->automaticMessage($firstConversation, 'Menu', ConversationCooldownKey::DepartmentMenu, 300);
        $firstKey = $this->automaticMessage($firstConversation, 'Saudacao', ConversationCooldownKey::InitialGreeting, 300);
        $otherTenant = $this->automaticMessage($secondConversation, 'Outra empresa', ConversationCooldownKey::InitialGreeting, 300);

        $this->dispatch($firstOrganization, $differentKey);
        $this->dispatch($firstOrganization, $firstKey);
        $this->dispatch($secondOrganization, $otherTenant);

        $this->assertSame('sent', $differentKey->fresh()->status);
        $this->assertSame('sent', $firstKey->fresh()->status);
        $this->assertSame('sent', $otherTenant->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_human_and_transactional_messages_never_enter_generic_cooldown(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $humanOne = $intents->createHumanText($conversation, $user, 'Mesmo texto');
        $humanOne->update(['payload' => ['cooldown_key' => ConversationCooldownKey::WaitingForAgent->value, 'cooldown_seconds' => 300]]);
        $humanTwo = $intents->createHumanText($conversation, $user, 'Mesmo texto');
        $humanTwo->update(['payload' => ['cooldown_key' => ConversationCooldownKey::WaitingForAgent->value, 'cooldown_seconds' => 300]]);
        $transactionalOne = $this->automaticMessage(
            $conversation,
            'Cobranca 1',
            ConversationCooldownKey::AutoReply,
            300,
            OutboundMessagePurpose::Transactional,
        );
        $transactionalTwo = $this->automaticMessage(
            $conversation,
            'Cobranca 2',
            ConversationCooldownKey::AutoReply,
            300,
            OutboundMessagePurpose::Transactional,
        );

        foreach ([$humanOne, $humanTwo, $transactionalOne, $transactionalTwo] as $message) {
            $this->dispatch($organization, $message);
            $this->assertSame('sent', $message->fresh()->status);
        }
        $this->assertCount(4, $this->provider->sent);
    }

    public function test_duplicate_policy_decides_before_cooldown(): void
    {
        [$organization, $conversation] = $this->fixture();
        $first = $this->automaticMessage($conversation, 'Conteudo igual', ConversationCooldownKey::InitialGreeting, 300);
        $second = $this->automaticMessage($conversation, 'Conteudo igual', ConversationCooldownKey::InitialGreeting, 300);

        $this->dispatch($organization, $first);
        $this->dispatch($organization, $second);

        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertSame(GovernorReasonCode::DuplicateWithinWindow->value, $second->fresh()->governor_reason_code);
    }

    public function test_cooldown_flag_off_allows_repeated_functional_key(): void
    {
        config(['message_governor.cooldown.enabled' => false]);
        [$organization, $conversation] = $this->fixture();
        $first = $this->automaticMessage($conversation, 'Primeira', ConversationCooldownKey::WaitingForAgent, 300);
        $second = $this->automaticMessage($conversation, 'Segunda', ConversationCooldownKey::WaitingForAgent, 300);

        $this->dispatch($organization, $first);
        $this->dispatch($organization, $second);

        $this->assertSame('sent', $second->fresh()->status);
        $this->assertCount(2, $this->provider->sent);
    }

    private function automaticMessage(
        Conversation $conversation,
        string $body,
        ConversationCooldownKey $key,
        int $seconds,
        OutboundMessagePurpose $purpose = OutboundMessagePurpose::Greeting,
    ): ConversationMessage {
        return app(OutboundIntentService::class)->createSystemText(
            $conversation,
            $body,
            OutboundMessageSource::Automation,
            $purpose,
            array_merge([
                'cooldown_key' => $key->value,
                'cooldown_seconds' => $seconds,
            ], $purpose === OutboundMessagePurpose::Transactional
                ? ['source' => 'payment_flow', 'event_type' => 'payment.confirmed'] : []),
        );
    }

    private function dispatch(Organization $organization, ConversationMessage $message): void
    {
        app(TenantContext::class)->run(
            $organization->id,
            fn () => app(OutboundDispatchService::class)->dispatch($message),
        );
    }

    private function fixture(string $name = 'Empresa'): array
    {
        $organization = Organization::create(['name' => $name, 'is_active' => true, 'plan' => 'pro']);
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
            'phone' => '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT),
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

final class PhaseThreeCooldownProvider implements MessagingProvider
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
