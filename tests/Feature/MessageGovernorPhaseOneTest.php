<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\DeterministicMessageGovernor;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\GovernorDecision;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessageGovernor;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\PassThroughMessageGovernor;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    private RecordingMessagingProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'event_engine.enabled' => true,
            'event_engine.connection' => 'database',
            'message_governor.enabled' => true,
        ]);
        Queue::fake();

        $this->provider = new RecordingMessagingProvider;
        $this->app->instance(
            MessagingProviderRegistry::class,
            new MessagingProviderRegistry([$this->provider]),
        );
    }

    public function test_enabled_governor_allows_human_message_and_calls_provider_once(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(MessageService::class)->createOutboundMessage($conversation, $user, 'Mensagem intacta');

        $this->process($organization, $message);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('human', $message->outbound_source);
        $this->assertSame('conversation', $message->outbound_purpose);
        $this->assertSame('normal', $message->outbound_priority);
        $this->assertSame('allowed', $message->governor_status);
        $this->assertSame('pass_through', $message->governor_reason_code);
        $this->assertSame(DeterministicMessageGovernor::POLICY_VERSION, $message->governor_policy_version);
        $this->assertNotNull($message->governed_at);
        $this->assertSame('Mensagem intacta', $message->body);
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame('Mensagem intacta', $this->provider->sent[0]->content);
    }

    public function test_disabled_governor_uses_same_pipeline_and_calls_provider_once(): void
    {
        config(['message_governor.enabled' => false]);
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(MessageService::class)->createOutboundMessage($conversation, $user, 'Flag desligada');

        $this->process($organization, $message);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('allowed', $message->governor_status);
        $this->assertSame('governor_disabled', $message->governor_reason_code);
        $this->assertSame(PassThroughMessageGovernor::POLICY_VERSION, $message->governor_policy_version);
        $this->assertNotNull($message->governed_at);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_governor_failure_is_logged_without_content_and_non_applicable_human_policy_does_not_block(): void
    {
        $this->app->instance(MessageGovernor::class, new class implements MessageGovernor
        {
            public function evaluate(OutboundMessageIntent $intent): GovernorDecision
            {
                throw new RuntimeException('Controlled Governor failure');
            }
        });
        $logHandler = new TestHandler;
        Log::getLogger()->pushHandler($logHandler);
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(MessageService::class)->createOutboundMessage($conversation, $user, 'Conteudo sensivel');

        $this->process($organization, $message);

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('policy_evaluation_failed', $message->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
        $record = collect($logHandler->getRecords())->first(
            static fn ($record): bool => $record->message === 'Message Governor evaluation failed.'
        );
        $this->assertNotNull($record);
        $this->assertSame('message_governor.evaluation_failed', $record->context['event']);
        $this->assertSame($message->id, $record->context['message_id']);
        $this->assertSame($message->organization_id, $record->context['organization_id']);
        $this->assertNotContains('Conteudo sensivel', $record->context);
    }

    public function test_reply_context_is_preserved_through_governor_and_provider(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $replyTarget = ConversationMessage::create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'external_message_id' => 'provider-original-1',
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem original',
            'status' => 'received',
            'received_at' => now(),
            'payload' => [],
        ]);
        $message = app(MessageService::class)->createOutboundMessage(
            $conversation,
            $user,
            'Resposta',
            $replyTarget,
        );

        $this->process($organization, $message);

        $message->refresh();
        $this->assertSame($replyTarget->id, $message->reply_to_message_id);
        $this->assertSame('provider-original-1', $message->reply_to_external_message_id);
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame('provider-original-1', $this->provider->sent[0]->replyTo);
    }

    public function test_governor_state_remains_isolated_between_organizations(): void
    {
        [$firstOrganization, $firstConversation, $firstUser] = $this->fixture('Primeira');
        [$secondOrganization, $secondConversation, $secondUser] = $this->fixture('Segunda');
        $first = app(MessageService::class)->createOutboundMessage($firstConversation, $firstUser, 'Primeira mensagem');
        $second = app(MessageService::class)->createOutboundMessage($secondConversation, $secondUser, 'Segunda mensagem');

        $this->process($firstOrganization, $first);
        $this->process($secondOrganization, $second);

        $this->assertCount(2, $this->provider->sent);
        $expectedTenantIds = [$firstOrganization->id, $secondOrganization->id];
        $actualTenantIds = array_map(
            static fn (OutboundMessageDTO $message): int => $message->tenantId,
            $this->provider->sent,
        );
        sort($expectedTenantIds);
        sort($actualTenantIds);
        $this->assertSame($expectedTenantIds, $actualTenantIds);
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $first->id,
            'organization_id' => $firstOrganization->id,
            'conversation_id' => $firstConversation->id,
            'governor_status' => 'allowed',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $second->id,
            'organization_id' => $secondOrganization->id,
            'conversation_id' => $secondConversation->id,
            'governor_status' => 'allowed',
        ]);
    }

    private function process(Organization $organization, ConversationMessage $message): void
    {
        $event = app(DomainEventBus::class)->record(
            $organization->id,
            $message->conversation_id,
            'message.send_requested',
            ['message_id' => $message->id],
            'message.send_requested:'.$message->id,
        );

        (new ProcessDomainEvent($event->id, $organization->id))->handle();
    }

    private function fixture(string $suffix = 'Empresa'): array
    {
        $organization = Organization::create([
            'name' => $suffix,
            'is_active' => true,
            'plan' => 'pro',
            'settings' => ['automation_engine' => 'external'],
        ]);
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
            'phone' => '551199999'.str_pad((string) $organization->id, 4, '0', STR_PAD_LEFT),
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
            'role' => 'admin',
            'is_active' => true,
        ]);

        return [$organization, $conversation, $user];
    }
}

final class RecordingMessagingProvider implements MessagingProvider
{
    /** @var list<OutboundMessageDTO> */
    public array $sent = [];

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        throw new RuntimeException('Inbound parsing is not used by this test provider.');
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $this->sent[] = $message;

        return new ProviderMessageResult(
            ok: true,
            status: 200,
            providerMessageId: 'fake-'.count($this->sent),
        );
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
