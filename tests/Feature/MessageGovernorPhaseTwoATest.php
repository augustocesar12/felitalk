<?php

namespace Tests\Feature;

use App\Jobs\RetryWhatsappOutboundMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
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
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\OutboundRetryPolicy;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\OutboundMessageRetryService;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorPhaseTwoATest extends TestCase
{
    use RefreshDatabase;

    private PhaseTwoRecordingProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        config(['event_engine.enabled' => true, 'message_governor.enabled' => true]);
        Queue::fake();
        $this->provider = new PhaseTwoRecordingProvider;
        $this->app->instance(
            MessagingProviderRegistry::class,
            new MessagingProviderRegistry([$this->provider]),
        );
    }

    public function test_application_key_returns_the_same_logical_message_and_request_event(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $intents = app(OutboundIntentService::class);

        $first = $intents->createHumanText($conversation, $user, 'Enviar uma vez', idempotencyKey: 'browser-action-123');
        $second = $intents->createHumanText($conversation, $user, 'Enviar uma vez', idempotencyKey: 'browser-action-123');
        $firstEvent = $intents->request($first);
        $secondEvent = $intents->request($second);

        $this->assertSame($first->id, $second->id);
        $this->assertSame($firstEvent->id, $secondEvent->id);
        $this->assertSame('application:'.hash('sha256', 'browser-action-123'), $first->idempotency_key);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('domain_events', 1);
    }

    public function test_repeated_panel_request_key_returns_one_persisted_intent(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $payload = [
            'body' => 'Clique duplicado',
            'idempotency_key' => 'panel-action-'.str_repeat('a', 24),
        ];

        $first = $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", $payload)
            ->assertOk();
        $second = $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", $payload)
            ->assertOk();

        $this->assertSame($first->json('message.id'), $second->json('message.id'));
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertSame(1, DomainEvent::query()->where('type', 'message.send_requested')->count());
        $this->assertSame(1, DomainEvent::query()->where('type', 'conversation.human_taken_over')->count());
    }

    public function test_repeated_attachment_request_key_reuses_message_and_attachment(): void
    {
        Storage::fake('local');
        [$organization, $conversation, $user] = $this->fixture();
        $key = 'attachment-action-'.str_repeat('b', 20);

        $first = $this->actingAs($user)->postJson(
            "/conversations/{$conversation->id}/attachments",
            [
                'attachment' => UploadedFile::fake()->create('comprovante.pdf', 10, 'application/pdf'),
                'idempotency_key' => $key,
            ],
        )->assertOk();
        $second = $this->actingAs($user)->postJson(
            "/conversations/{$conversation->id}/attachments",
            [
                'attachment' => UploadedFile::fake()->create('comprovante.pdf', 10, 'application/pdf'),
                'idempotency_key' => $key,
            ],
        )->assertOk();

        $this->assertSame($first->json('message.id'), $second->json('message.id'));
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseCount('conversation_attachments', 1);
        $this->assertSame(1, DomainEvent::query()->where('type', 'message.send_requested')->count());
        $this->assertSame(1, DomainEvent::query()->where('type', 'conversation.human_taken_over')->count());
    }

    public function test_duplicate_dispatch_and_reentrant_claim_call_provider_once(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $message = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Claim atomico');
        $this->assertSame($this->provider, app(MessagingProviderRegistry::class)->get('evolution_go'));
        $dispatch = app(OutboundDispatchService::class);
        $this->provider->duringSend = fn () => $dispatch->dispatch($message);

        app(TenantContext::class)->run($organization->id, function () use ($dispatch, $message): void {
            $dispatch->dispatch($message);
            $dispatch->dispatch($message);
        });

        $message->refresh();
        $this->assertSame('sent', $message->status, $message->toJson());
        $this->assertSame(1, $message->send_attempts);
        $this->assertNotNull($message->last_send_attempt_at);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_identity_is_stable_for_text_media_and_reply(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $replyTarget = ConversationMessage::create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'external_message_id' => 'incoming-1',
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Original',
            'status' => 'received',
            'payload' => [],
        ]);
        $intents = app(OutboundIntentService::class);
        $text = $intents->createHumanText($conversation, $user, 'Texto');
        $media = $intents->createHumanMedia($conversation, $user, 'Legenda', 'image', 'image/png');
        $reply = $intents->createHumanText($conversation, $user, 'Resposta', $replyTarget);

        foreach ([$text, $media, $reply] as $message) {
            $this->assertSame('message:'.$message->id, $message->idempotency_key);
        }
        $this->assertSame($replyTarget->id, $reply->reply_to_message_id);
        $this->assertSame('incoming-1', $reply->reply_to_external_message_id);
    }

    public function test_same_textual_key_is_isolated_by_tenant_and_instance(): void
    {
        [$firstOrganization, $firstConversation, $firstUser] = $this->fixture('Primeira');
        [$secondOrganization, $secondConversation, $secondUser] = $this->fixture('Segunda');
        $secondInstance = WhatsappInstance::create([
            'organization_id' => $firstOrganization->id,
            'name' => 'Secundaria',
            'provider' => 'evolution_go',
            'instance_key' => 'secondary-'.$firstOrganization->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $otherConversation = Conversation::create([
            'organization_id' => $firstOrganization->id,
            'contact_id' => $firstConversation->contact_id,
            'whatsapp_instance_id' => $secondInstance->id,
            'current_department_id' => $firstConversation->current_department_id,
            'origin' => 'whatsapp',
            'status' => 'waiting',
            'opened_at' => now(),
        ]);
        $intents = app(OutboundIntentService::class);

        $first = $intents->createHumanText($firstConversation, $firstUser, 'A', idempotencyKey: 'shared-key');
        $otherTenant = $intents->createHumanText($secondConversation, $secondUser, 'B', idempotencyKey: 'shared-key');
        $otherInstance = $intents->createHumanText($otherConversation, $firstUser, 'C', idempotencyKey: 'shared-key');

        $this->assertNotSame($first->id, $otherTenant->id);
        $this->assertNotSame($first->id, $otherInstance->id);
        $this->assertSame($first->idempotency_key, $otherTenant->idempotency_key);
        $this->assertSame($first->idempotency_key, $otherInstance->idempotency_key);
        $this->assertDatabaseCount('conversation_messages', 3);
    }

    public function test_database_rejects_duplicate_key_inside_same_tenant_and_instance(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $first = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Primeira');

        $this->expectException(QueryException::class);
        ConversationMessage::create(array_merge(
            $first->only([
                'organization_id', 'conversation_id', 'department_id', 'whatsapp_instance_id',
                'direction', 'sender_type', 'outbound_source', 'outbound_purpose', 'outbound_priority',
                'contact_phone', 'message_type', 'status', 'governor_status', 'payload',
            ]),
            ['body' => 'Duplicada', 'idempotency_key' => $first->idempotency_key],
        ));
    }

    public function test_failure_policy_separates_definitive_transient_and_uncertain_outcomes(): void
    {
        $policy = app(OutboundRetryPolicy::class);

        $this->assertSame('definitive_failure', $policy->classify(['status' => 400])->value);
        $this->assertSame('transient_retryable', $policy->classify(['failure_class' => 'retryable_safe'])->value);
        foreach ([408, 429, 500, 504, 0] as $status) {
            $this->assertSame('delivery_uncertain', $policy->classify(['status' => $status])->value);
        }
    }

    public function test_safe_transient_retry_reuses_message_key_and_canonical_dispatch(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->provider->results = [
            new ProviderMessageResult(false, 503, metadata: ['failure_class' => 'retryable_safe']),
            new ProviderMessageResult(true, 200, 'provider-after-retry'),
        ];
        $intents = app(OutboundIntentService::class);
        $message = $intents->createHumanText($conversation, $user, 'Retry seguro');
        $originalKey = $message->idempotency_key;

        $intents->request($message);
        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame(1, data_get($message->payload, 'auto_retry.attempts'));
        Queue::assertPushed(RetryWhatsappOutboundMessage::class, 1);

        (new RetryWhatsappOutboundMessage($message->id, $organization->id))->handle(
            app(OutboundMessageRetryService::class),
            app(TenantContext::class),
        );

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame($originalKey, $message->idempotency_key);
        $this->assertSame(2, $message->send_attempts);
        $this->assertCount(2, $this->provider->sent);
        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertSame(1, $message->payload['retry_count']);
    }

    public function test_uncertain_delivery_requires_reconciliation_and_never_schedules_retry(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->provider->results = [new ProviderMessageResult(false, 504)];
        $intents = app(OutboundIntentService::class);
        $message = $intents->createHumanText($conversation, $user, 'Resultado incerto');

        $event = $intents->request($message);

        $message->refresh();
        $this->assertSame('sending', $message->status);
        $this->assertTrue($message->payload['delivery_uncertain']);
        $this->assertTrue($message->payload['requires_reconciliation']);
        $this->assertSame('delivery_uncertain', $message->payload['failure_class']);
        $this->assertSame('failed', $event->fresh()->status);
        Queue::assertNotPushed(RetryWhatsappOutboundMessage::class);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages/{$message->id}/retry")
            ->assertStatus(409);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_definitive_failure_is_failed_without_retry_or_reconciliation(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $conversation, $user] = $this->fixture();
        $this->provider->results = [new ProviderMessageResult(false, 400)];
        $intents = app(OutboundIntentService::class);
        $message = $intents->createHumanText($conversation, $user, 'Falha definitiva');

        $intents->request($message);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('definitive_failure', $message->payload['failure_class']);
        $this->assertFalse($message->payload['delivery_uncertain']);
        Queue::assertNotPushed(RetryWhatsappOutboundMessage::class);
    }

    public function test_identical_automation_is_suppressed_with_controlled_text_normalization(): void
    {
        [$organization, $conversation] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText(
            $conversation,
            "Aviso\r\nrepetido",
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $second = $intents->createSystemText(
            $conversation,
            "  Aviso\nrepetido  ",
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatchForTenant($organization, $first);
        $this->dispatchForTenant($organization, $second);

        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertSame('suppressed', $second->fresh()->governor_status);
        $this->assertSame('duplicate_within_window', $second->fresh()->governor_reason_code);
        $this->assertSame('v2-deterministic-dedup', $second->fresh()->governor_policy_version);
        $this->assertSame($first->fresh()->deduplication_fingerprint, $second->fresh()->deduplication_fingerprint);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_shadow_mode_records_would_suppress_but_sends_both_messages(): void
    {
        config([
            'message_governor.enabled' => false,
            'message_governor.shadow_enabled' => true,
        ]);
        $logHandler = new TestHandler;
        Log::getLogger()->pushHandler($logHandler);
        [$organization, $conversation] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText(
            $conversation,
            'Duplicata observada',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $second = $intents->createSystemText(
            $conversation,
            'Duplicata observada',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatchForTenant($organization, $first);
        $this->dispatchForTenant($organization, $second);

        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('sent', $second->fresh()->status);
        $this->assertSame('allowed', $second->fresh()->governor_status);
        $this->assertSame(GovernorReasonCode::ShadowWouldSuppress->value, $second->fresh()->governor_reason_code);
        $this->assertCount(2, $this->provider->sent);
        $record = collect($logHandler->getRecords())->first(
            static fn ($record): bool => ($record->context['event'] ?? null) === 'message_governor.shadow_decision'
        );
        $this->assertNotNull($record);
        $this->assertSame(GovernorReasonCode::DuplicateWithinWindow->value, $record->context['reason']);
        $this->assertSame('suppress', $record->context['would_decision']);
        $this->assertArrayNotHasKey('content', $record->context);
    }

    public function test_same_automation_after_window_is_sent_again(): void
    {
        config(['message_governor.deduplication.windows.automation.conversation' => 10]);
        Carbon::setTestNow('2026-10-07 12:00:00');
        [$organization, $conversation] = $this->fixture();
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText(
            $conversation,
            'Aviso temporal',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );
        $this->dispatchForTenant($organization, $first);
        Carbon::setTestNow(now()->addSeconds(11));
        $second = $intents->createSystemText(
            $conversation,
            'Aviso temporal',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation,
        );

        $this->dispatchForTenant($organization, $second);

        $this->assertSame('sent', $second->fresh()->status);
        $this->assertCount(2, $this->provider->sent);
        Carbon::setTestNow();
    }

    public function test_human_transactional_reply_media_and_routing_messages_are_never_suppressed(): void
    {
        [$organization, $conversation, $user] = $this->fixture();
        $intents = app(OutboundIntentService::class);

        $humanOne = $intents->createHumanText($conversation, $user, 'Mesmo texto');
        $humanTwo = $intents->createHumanText($conversation, $user, 'Mesmo texto');
        $this->dispatchForTenant($organization, $humanOne);
        $this->dispatchForTenant($organization, $humanTwo);

        $transactionalOne = $intents->createSystemText($conversation, 'PIX', OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional);
        $transactionalTwo = $intents->createSystemText($conversation, 'PIX', OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional);
        $this->dispatchForTenant($organization, $transactionalOne);
        $this->dispatchForTenant($organization, $transactionalTwo);

        $routingOne = $intents->createSystemText($conversation, 'Transferido', OutboundMessageSource::System, OutboundMessagePurpose::Routing);
        $routingTwo = $intents->createSystemText($conversation, 'Transferido', OutboundMessageSource::System, OutboundMessagePurpose::Routing);
        $this->dispatchForTenant($organization, $routingOne);
        $this->dispatchForTenant($organization, $routingTwo);

        $replyTarget = ConversationMessage::create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'external_message_id' => 'reply-exemption-target',
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Original',
            'status' => 'received',
            'payload' => [],
        ]);
        $replyOne = $intents->createHumanText($conversation, $user, 'Resposta igual', $replyTarget);
        $replyTwo = $intents->createHumanText($conversation, $user, 'Resposta igual', $replyTarget);
        $this->dispatchForTenant($organization, $replyOne);
        $this->dispatchForTenant($organization, $replyTwo);

        $mediaOne = $intents->createSystemMedia($conversation, null, 'image', 'image/png', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $mediaTwo = $intents->createSystemMedia($conversation, null, 'image', 'image/png', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $this->assertSame('allow', app(MessageGovernor::class)->evaluate(OutboundMessageIntent::fromMessage($mediaOne))->type->value);
        $this->assertSame('allow', app(MessageGovernor::class)->evaluate(OutboundMessageIntent::fromMessage($mediaTwo))->type->value);

        $this->assertCount(8, $this->provider->sent);
        foreach ([$humanOne, $humanTwo, $transactionalOne, $transactionalTwo, $routingOne, $routingTwo, $replyOne, $replyTwo] as $message) {
            $this->assertSame('sent', $message->fresh()->status);
        }
    }

    public function test_duplicate_scope_isolated_by_destination_and_tenant(): void
    {
        [$firstOrganization, $firstConversation] = $this->fixture('Primeira');
        [$secondOrganization, $secondConversation] = $this->fixture('Segunda');
        $otherContact = Contact::create([
            'organization_id' => $firstOrganization->id,
            'name' => 'Outro cliente',
            'phone' => '5511888888888',
            'is_active' => true,
        ]);
        $otherConversation = Conversation::create([
            'organization_id' => $firstOrganization->id,
            'contact_id' => $otherContact->id,
            'whatsapp_instance_id' => $firstConversation->whatsapp_instance_id,
            'current_department_id' => $firstConversation->current_department_id,
            'origin' => 'whatsapp',
            'status' => 'waiting',
            'opened_at' => now(),
        ]);
        $intents = app(OutboundIntentService::class);
        $messages = [
            [$firstOrganization, $intents->createSystemText($firstConversation, 'Aviso comum', OutboundMessageSource::Bot, OutboundMessagePurpose::Conversation)],
            [$firstOrganization, $intents->createSystemText($otherConversation, 'Aviso comum', OutboundMessageSource::Bot, OutboundMessagePurpose::Conversation)],
            [$secondOrganization, $intents->createSystemText($secondConversation, 'Aviso comum', OutboundMessageSource::Bot, OutboundMessagePurpose::Conversation)],
        ];

        foreach ($messages as [$organization, $message]) {
            $this->dispatchForTenant($organization, $message);
            $this->assertSame('sent', $message->fresh()->status);
        }
        $this->assertCount(3, $this->provider->sent);
    }

    private function dispatchForTenant(Organization $organization, ConversationMessage $message): void
    {
        app(TenantContext::class)->run(
            $organization->id,
            fn () => app(OutboundDispatchService::class)->dispatch($message),
        );
    }

    private function fixture(string $name = 'Empresa'): array
    {
        $organization = Organization::create([
            'name' => $name,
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

final class PhaseTwoRecordingProvider implements MessagingProvider
{
    /** @var list<OutboundMessageDTO> */
    public array $sent = [];

    public $duringSend = null;

    /** @var list<ProviderMessageResult> */
    public array $results = [];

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
        if ($this->duringSend !== null) {
            $callback = $this->duringSend;
            $this->duringSend = null;
            $callback();
        }

        return array_shift($this->results)
            ?? new ProviderMessageResult(true, 200, 'provider-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
