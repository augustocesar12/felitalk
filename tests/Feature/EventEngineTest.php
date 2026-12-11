<?php

namespace Tests\Feature;

use App\Jobs\DeliverDomainEvent;
use App\Jobs\ProcessDomainEvent;
use App\Jobs\RefreshErproLicense;
use App\Jobs\RetryWhatsappOutboundMessage;
use App\Models\AutomationWebhook;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\IntegrationApplication;
use App\Models\Opportunity;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Billing\ErproLicenseService;
use App\Services\Messaging\AutomationOperationsService;
use App\Services\Messaging\DomainEventBus;
use App\Services\WhatsApp\OutboundMessageRetryService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class EventEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.enabled' => true, 'event_engine.connection' => 'database']);
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_panel_text_and_attachment_are_queued_before_provider_io(): void
    {
        [$org, $conversation] = $this->fixture();
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user)->postJson('/conversations/'.$conversation->id.'/messages', ['body' => 'Teste fila'])
            ->assertOk()->assertJsonPath('message.status', 'pending');
        Http::assertNothingSent();
        $this->assertSame(1, DomainEvent::query()->where('type', 'conversation.human_taken_over')->count());
        $this->assertSame(1, DomainEvent::query()->where('type', 'message.send_requested')->count());
        $this->assertNull(ConversationMessage::sole()->sent_at);
        Storage::fake('local');
        $this->postJson('/conversations/'.$conversation->id.'/attachments', [
            'attachment' => UploadedFile::fake()->create('teste.pdf', 10, 'application/pdf'),
        ])->assertOk()->assertJsonPath('message.status', 'pending');
        $this->assertSame(1, DomainEvent::query()->where('type', 'conversation.human_taken_over')->count());
        $this->assertSame(2, DomainEvent::query()->where('type', 'message.send_requested')->count());
        $this->assertDatabaseCount('conversation_attachments', 1);
        Http::assertNothingSent();
    }

    public function test_uncertain_transport_is_not_retried_and_other_conversations_continue(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $this->postJson('/api/v1/integrations/commands', ['type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Teste'], $this->headers($client))->assertStatus(202);
        Http::fake(fn () => throw new ConnectionException('Timeout'));
        $event = DomainEvent::sole();
        try {
            (new ProcessDomainEvent($event->id))->handle();
        } catch (ConnectionException) {
        }
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame('sending', ConversationMessage::sole()->status);
        $this->assertTrue(ConversationMessage::sole()->payload['delivery_uncertain']);
        Http::fake(['*' => Http::response([])]);
        (new ProcessDomainEvent($event->id))->handle();
        Http::assertNothingSent();
        [$otherOrg, $otherConversation] = $this->fixture();
        $other = app(DomainEventBus::class)->record($otherOrg->id, $otherConversation->id, 'test', [], 'other');
        (new ProcessDomainEvent($other->id))->handle();
        $this->assertSame('completed', $other->fresh()->status);
    }

    public function test_external_message_command_rejects_priority_and_policy_override_fields(): void
    {
        [$organization, $conversation, $client] = $this->fixture();
        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Automated reply',
            'priority' => 'critical', 'purpose' => 'transactional', 'human_precedence_exempt' => true,
        ], $this->headers($client))->assertStatus(422);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('integration_commands', 0);
    }

    public function test_external_message_command_is_suppressed_after_verified_human_takeover(): void
    {
        [$organization, $conversation, $client, $instance] = $this->fixture();
        GovernorScopeFixture::enableAll($organization, $instance);
        config(['message_governor.enabled' => true, 'message_governor.human_precedence.enabled' => true]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin', 'is_active' => true]);
        $conversation->forceFill(['assigned_user_id' => $user->id, 'assigned_at' => now(), 'status' => 'open'])->save();
        $conversation->events()->create([
            'organization_id' => $organization->id, 'department_id' => $conversation->current_department_id,
            'user_id' => $user->id, 'event_type' => 'conversation.assigned',
            'description' => 'Assumida.', 'to_user_id' => $user->id,
        ]);
        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Resposta do n8n',
        ], $this->headers($client))->assertStatus(202);
        $event = DomainEvent::query()->where('type', 'message.send_requested')->sole();
        (new ProcessDomainEvent($event->id, $organization->id))->handle();
        $message = ConversationMessage::query()->sole();
        $this->assertSame('integration', $message->outbound_source);
        $this->assertSame('normal', $message->outbound_priority);
        $this->assertSame('suppressed', $message->status);
        $this->assertSame('human_precedence', $message->governor_reason_code);
        Http::assertNothingSent();
    }

    public function test_crm_command_is_idempotent_and_same_conversation_events_are_ordered(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $pipeline = Pipeline::query()->create([
            'organization_id' => $org->id, 'name' => 'Comercial', 'is_default' => true,
        ]);
        $stage = PipelineStage::query()->create([
            'organization_id' => $org->id, 'pipeline_id' => $pipeline->id,
            'name' => 'Novo', 'key' => 'new', 'default_probability' => 10,
        ]);
        $data = [
            'type' => 'opportunity.create', 'conversation_id' => $conversation->id,
            'title' => 'Interesse', 'value' => 125000,
        ];
        $firstResponse = $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertStatus(202);
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertStatus(202)
            ->assertExactJson($firstResponse->json());
        $this->assertDatabaseCount('opportunities', 1);
        $this->assertDatabaseCount('crm_opportunities', 0);
        $opportunity = Opportunity::query()->sole();
        $this->assertSame($pipeline->id, $opportunity->pipeline_id);
        $this->assertSame($stage->id, $opportunity->pipeline_stage_id);
        $this->assertSame($conversation->id, $opportunity->conversation_id);
        $this->assertSame(125000, $opportunity->estimated_value);
        $this->assertSame($client->id, $opportunity->metadata['integration_application_id']);
        $this->assertDatabaseHas('opportunity_activities', [
            'opportunity_id' => $opportunity->id, 'actor_id' => null, 'type' => 'created',
        ]);
        $this->assertDatabaseHas('audit_trails', [
            'organization_id' => $org->id, 'entity_id' => $opportunity->id,
            'action' => 'opportunity.created', 'source' => 'integration',
        ]);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($user)->get('/opportunities')->assertOk()->assertSee('Interesse');
        $first = DomainEvent::sole();
        $this->assertSame('opportunities', $first->payload['opportunity_type']);
        $second = app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', [], 'second');
        (new ProcessDomainEvent($second->id))->handle();
        $this->assertSame('pending', $second->fresh()->status);
        (new ProcessDomainEvent($first->id))->handle();
        (new ProcessDomainEvent($second->id))->handle();
        $this->assertSame('completed', $second->fresh()->status);
    }

    public function test_crm_command_requires_an_active_pipeline_without_writing_legacy_data(): void
    {
        [, $conversation, $client] = $this->fixture();

        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'opportunity.create', 'conversation_id' => $conversation->id, 'title' => 'Sem pipeline',
        ], $this->headers($client))->assertStatus(422)
            ->assertSee('Configure um pipeline ativo com ao menos uma etapa ativa.');

        $this->assertDatabaseCount('opportunities', 0);
        $this->assertDatabaseCount('crm_opportunities', 0);
        $this->assertDatabaseCount('integration_commands', 0);
        $this->assertDatabaseCount('domain_events', 0);
    }

    public function test_crm_command_respects_opportunities_entitlement_and_tenant_boundary(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $pipeline = Pipeline::query()->create(['organization_id' => $org->id, 'name' => 'Comercial']);
        PipelineStage::query()->create([
            'organization_id' => $org->id, 'pipeline_id' => $pipeline->id, 'name' => 'Novo', 'key' => 'new',
        ]);
        $client->update(['permissions' => ['read']]);
        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'opportunity.create', 'conversation_id' => $conversation->id, 'title' => 'Sem permissao',
        ], $this->headers($client))->assertForbidden();

        $client->update(['permissions' => ['read', 'crm:write']]);
        $org->update(['settings' => ['feature_entitlements' => ['opportunities' => false]]]);

        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'opportunity.create', 'conversation_id' => $conversation->id, 'title' => 'Negada',
        ], $this->headers($client))->assertForbidden();

        $org->update(['settings' => ['feature_entitlements' => ['opportunities' => true]]]);
        [$otherOrg, $otherConversation] = $this->fixture();
        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'opportunity.create', 'conversation_id' => $otherConversation->id, 'title' => 'Outro tenant',
        ], $this->headers($client, 'tenant-boundary'))->assertNotFound();

        $this->assertNotSame($org->id, $otherOrg->id);
        $this->assertDatabaseCount('opportunities', 0);
        $this->assertDatabaseCount('crm_opportunities', 0);
    }

    private function fixture(): array
    {
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true, 'plan' => 'pro', 'settings' => ['automation_engine' => 'external']]);
        $dept = Department::create(['organization_id' => $org->id, 'name' => 'Atendimento', 'slug' => 'main', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Principal', 'provider' => 'evolution_go',
            'instance_key' => 'test-'.$org->id, 'base_url' => 'https://evolution.example.test', 'api_key' => 'secret', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Cliente', 'phone' => '5511999999999', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $org->id, 'contact_id' => $contact->id, 'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $dept->id, 'origin' => 'whatsapp', 'status' => 'waiting', 'opened_at' => now()]);
        $client = IntegrationApplication::create(['organization_id' => $org->id, 'name' => 'n8n', 'client_id' => 'client-'.$org->id,
            'secret_hash' => hash('sha256', 'test-secret'), 'allowed_origins' => [], 'permissions' => ['read', 'messages:send', 'crm:write'], 'is_active' => true]);

        return [$org, $conversation, $client, $instance];
    }

    private function headers($client, $key = 'test-1'): array
    {
        return ['X-Client-Id' => $client->client_id, 'Authorization' => 'Bearer test-secret', 'Idempotency-Key' => $key];
    }

    public function test_received_message_is_durable_before_automation_and_duplicate_webhook_is_ignored(): void
    {
        [$org, , , $instance] = $this->fixture();
        config(['services.evolution_go.webhook_secret' => 'test-webhook-secret']);
        $payload = ['instance' => $instance->instance_key, 'data' => ['key' => ['id' => 'remote-1', 'remoteJid' => '5511999999999@s.whatsapp.net', 'fromMe' => false],
            'pushName' => 'Cliente', 'message' => ['conversation' => 'Ola']]];
        $this->postJson('/webhooks/evolution-go', $payload, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk();
        Http::assertNothingSent();
        $event = DomainEvent::sole();
        $this->assertSame('pending', $event->status);
        $this->postJson('/webhooks/evolution-go', $payload, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('domain_events', 1);
        (new ProcessDomainEvent($event->id))->handle();
        $this->assertSame('completed', $event->fresh()->status);
    }

    public function test_license_revoked_after_inbound_enqueue_prevents_worker_effects(): void
    {
        [$org, , , $instance] = $this->fixture();
        config(['services.evolution_go.webhook_secret' => 'test-webhook-secret']);
        $payload = ['instance' => $instance->instance_key, 'data' => ['key' => [
            'id' => 'revoked-1', 'remoteJid' => '5511999999999@s.whatsapp.net', 'fromMe' => false,
        ], 'message' => ['conversation' => 'Ola']]];
        $this->postJson('/webhooks/evolution-go', $payload, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk();
        $event = DomainEvent::sole();
        $org->update(['settings' => ['feature_entitlements' => ['attendance' => false]]]);

        (new ProcessDomainEvent($event->id, $org->id))->handle();
        $this->assertSame('completed', $event->fresh()->status);
        $this->assertSame('entitlement_denied', $event->fresh()->error);
        $this->assertDatabaseCount('event_deliveries', 0);
        Http::assertNothingSent();
    }

    public function test_retry_job_cannot_load_a_message_from_another_tenant(): void
    {
        [$owner, $conversation] = $this->fixture();
        [$other] = $this->fixture();
        $message = ConversationMessage::create(['organization_id' => $owner->id,
            'conversation_id' => $conversation->id, 'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound', 'sender_type' => 'system', 'message_type' => 'text',
            'body' => 'Teste', 'status' => 'failed']);

        (new RetryWhatsappOutboundMessage($message->id, $other->id))->handle(
            app(OutboundMessageRetryService::class), app(TenantContext::class)
        );
        $this->assertSame('failed', $message->fresh()->status);
        Http::assertNothingSent();
        $this->assertFalse(app(TenantContext::class)->hasTenant());
    }

    public function test_license_revoked_after_outbound_enqueue_blocks_external_send(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $this->postJson('/api/v1/integrations/commands', [
            'type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Nao enviar',
        ], $this->headers($client))->assertStatus(202);
        $org->update(['settings' => ['feature_entitlements' => ['attendance' => false]]]);

        (new ProcessDomainEvent(DomainEvent::sole()->id, $org->id))->handle();
        Http::assertNothingSent();
        $this->assertSame('failed', ConversationMessage::sole()->status);
    }

    public function test_legacy_retry_classifies_ambiguous_http_results_as_unknown(): void
    {
        $retry = app(OutboundMessageRetryService::class);
        foreach ([408, 429, 500, 504] as $status) {
            $this->assertSame('outcome_unknown', $retry->failureClass(['status' => $status]));
        }
        $this->assertSame('outcome_unknown', $retry->failureClass(['message' => 'timeout']));
        $this->assertSame('outcome_unknown', $retry->failureClass(['message' => 'Connection refused']));
        $this->assertSame('permanent_failure', $retry->failureClass(['status' => 400]));
        $this->assertSame('retryable_safe', $retry->failureClass(['failure_class' => 'retryable_safe']));
    }

    public function test_command_is_tenant_scoped_idempotent_and_sends_only_in_worker(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $data = ['type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Ola'];
        $first = $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertStatus(202);
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertExactJson($first->json());
        $this->assertDatabaseCount('conversation_messages', 1);
        Http::assertNothingSent();
        Http::fake(['*' => Http::response(['key' => ['id' => 'sent-1']])]);
        $event = DomainEvent::sole();
        (new ProcessDomainEvent($event->id))->handle();
        (new ProcessDomainEvent($event->id))->handle();
        Http::assertSentCount(1);
        $this->assertSame('sent', ConversationMessage::sole()->status);
        $data['body'] = 'Outro';
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertStatus(409);
        [, $other] = $this->fixture();
        $data['conversation_id'] = $other->id;
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client, 'other'))->assertNotFound();
    }

    public function test_permission_and_license_denial_block_commands(): void
    {
        [$org, $conversation, $client] = $this->fixture();
        $client->update(['permissions' => ['read']]);
        $data = ['type' => 'message.send', 'conversation_id' => $conversation->id, 'body' => 'Ola'];
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertForbidden();
        $client->update(['permissions' => ['messages:send']]);
        OrganizationLicense::create(['organization_id' => $org->id, 'erpro_tenant_id' => '123', 'credentials' => [],
            'checked_at' => now(), 'valid_until' => now()->addHour(), 'snapshot' => ['valid' => false, 'modules' => []]]);
        $this->postJson('/api/v1/integrations/commands', $data, $this->headers($client))->assertForbidden();
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_context_queries_cannot_cross_tenants(): void
    {
        [, $conversation, $client] = $this->fixture();
        [, $other] = $this->fixture();
        $this->getJson('/api/v1/integrations/conversations/'.$conversation->id, $this->headers($client))->assertOk()->assertJsonPath('id', $conversation->id);
        $this->getJson('/api/v1/integrations/conversations/'.$other->id, $this->headers($client))->assertNotFound();
        $this->getJson('/api/v1/integrations/conversations/'.$other->id.'/messages', $this->headers($client))->assertNotFound();
        $client->update(['is_active' => false]);
        $this->getJson('/api/v1/integrations/capabilities', $this->headers($client))->assertUnauthorized();
    }

    public function test_outbox_rolls_back_with_business_transaction_and_deduplicates(): void
    {
        [$org, $conversation] = $this->fixture();
        DB::beginTransaction();
        app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', [], 'same');
        DB::rollBack();
        $this->assertDatabaseCount('domain_events', 0);
        app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', [], 'same');
        app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', [], 'same');
        $this->assertDatabaseCount('domain_events', 1);
    }

    public function test_signed_delivery_retries_without_reexecuting_conversation_rules(): void
    {
        [$org, $conversation] = $this->fixture();
        config(['event_engine.webhook_hosts' => ['n8n.example.test']]);
        $hook = AutomationWebhook::create(['organization_id' => $org->id, 'event_name' => 'test', 'webhook_url' => 'https://n8n.example.test/hook', 'secret' => 'shared-secret', 'is_active' => true]);
        $event = app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', ['safe' => true], 'delivery');
        (new ProcessDomainEvent($event->id))->handle();
        $delivery = EventDelivery::sole();
        Http::fake(['*' => Http::sequence()->push([], 503)->push([], 200)]);
        (new DeliverDomainEvent($delivery->id))->handle();
        $this->assertSame('pending', $delivery->fresh()->status);
        $this->travel(2)->minutes();
        (new DeliverDomainEvent($delivery->id))->handle();
        $this->assertSame('delivered', $delivery->fresh()->status);
        Http::assertSent(fn ($request) => $request->header('X-FeliTalk-Signature')[0] === hash_hmac('sha256', $request->header('X-FeliTalk-Timestamp')[0].'.'.$request->body(), 'shared-secret'));
    }

    public function test_receiver_connectivity_probe_uses_the_versioned_hmac_contract(): void
    {
        [$org] = $this->fixture();
        config(['event_engine.webhook_hosts' => ['n8n.example.test']]);
        $hook = AutomationWebhook::create([
            'organization_id' => $org->id,
            'name' => 'Shadow 1.9.4.1',
            'event_name' => 'message.received',
            'webhook_url' => 'https://n8n.example.test/hook',
            'secret' => 'shared-secret',
            'is_active' => true,
        ]);
        Http::fake(['*' => Http::response(['accepted' => true], 200)]);

        $result = app(AutomationOperationsService::class)->test($hook);

        $this->assertTrue($result['success']);
        $this->assertSame('success', $hook->fresh()->last_test_status);
        Http::assertSent(function ($request): bool {
            $timestamp = $request->header('X-FeliTalk-Timestamp')[0] ?? '';

            return ($request->header('X-FeliTalk-Signature-Version')[0] ?? null) === 'v1'
                && ($request->header('X-FeliTalk-Test')[0] ?? null) === 'true'
                && ($request->header('X-FeliTalk-Signature')[0] ?? null)
                    === hash_hmac('sha256', $timestamp.'.'.$request->body(), 'shared-secret');
        });
    }

    public function test_final_delivery_failure_creates_alert_and_activates_customer_fallback(): void
    {
        [$org, $conversation] = $this->fixture();
        $conversation->update(['status' => 'open', 'assigned_user_id' => User::factory()->create(['organization_id' => $org->id])->id]);
        $org->update(['settings' => ['automation_engine' => 'external', 'automation_configuration' => [
            'failure_threshold' => 1, 'fallback_action' => 'human_handoff', 'request_timeout_seconds' => 5,
        ]]]);
        config(['event_engine.webhook_hosts' => ['n8n.example.test']]);
        $hook = AutomationWebhook::create(['organization_id' => $org->id, 'name' => 'Fluxo crítico', 'event_name' => 'test',
            'webhook_url' => 'https://n8n.example.test/hook', 'secret' => str_repeat('s', 32), 'is_active' => true]);
        $event = app(DomainEventBus::class)->record($org->id, $conversation->id, 'test', [], 'fallback');
        (new ProcessDomainEvent($event->id))->handle();
        $delivery = EventDelivery::sole();
        $delivery->update(['attempts' => 5]);
        Http::fake(['*' => Http::response([], 503)]);

        (new DeliverDomainEvent($delivery->id))->handle();

        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertSame('internal', $org->fresh()->settings['automation_engine']);
        $this->assertSame('waiting', $conversation->fresh()->status);
        $this->assertNull($conversation->fresh()->assigned_user_id);
        $this->assertSame(1, $hook->fresh()->consecutive_failures);
        $this->assertDatabaseHas('platform_alerts', ['organization_id' => $org->id, 'automation_webhook_id' => $hook->id,
            'type' => 'automation.delivery_failed', 'severity' => 'critical']);
    }

    public function test_integration_credentials_enforce_expiry_and_ip_allowlist(): void
    {
        [, $conversation, $client] = $this->fixture();
        $client->update(['allowed_ips' => ['203.0.113.10']]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.5'])
            ->getJson('/api/v1/integrations/conversations/'.$conversation->id, $this->headers($client))->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->getJson('/api/v1/integrations/conversations/'.$conversation->id, $this->headers($client))->assertOk();
        $client->update(['allowed_ips' => [], 'expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/integrations/conversations/'.$conversation->id, $this->headers($client))->assertUnauthorized();
    }

    public function test_erpro_contract_cache_outage_and_revocation(): void
    {
        [$org] = $this->fixture();
        config(['event_engine.erpro_url' => 'https://erpro.example.test']);
        $uuid = (string) Str::uuid();
        $license = OrganizationLicense::create(['organization_id' => $org->id, 'erpro_tenant_id' => '123',
            'credentials' => ['client_id' => 'c', 'client_secret' => 's', 'license_key' => 'key', 'app_slug' => 'felitalk', 'installation_uuid' => $uuid]]);
        Http::fake(['*' => Http::sequence()->push(['valid' => true, 'tenant' => ['id' => 123], 'app' => ['slug' => 'felitalk'],
            'installation' => ['uuid' => $uuid], 'license' => ['key' => 'key', 'modules' => ['conversations']]])->push([], 503)->push(['valid' => false], 423)]);
        $this->assertTrue($org->hasFeature('conversations'), 'Initial ERPRO grant should authorize conversations.');
        $this->assertFalse($org->hasFeature('crm'), 'Absent ERPRO entitlement must remain denied.');
        Http::assertSentCount(1);
        $this->travel(16)->minutes();
        $this->assertTrue($org->hasFeature('conversations'), 'Transport outage should preserve a grant inside grace.');
        Queue::assertPushed(RefreshErproLicense::class, 1);
        (new RefreshErproLicense($license->id, 'erpro-license-refresh-queued:'.$license->id))->handle(app(ErproLicenseService::class));
        $this->travel(16)->minutes();
        $this->assertTrue($org->hasFeature('conversations'), 'A stale grant is returned while its background refresh is queued.');
        Queue::assertPushed(RefreshErproLicense::class, 2);
        (new RefreshErproLicense($license->id, 'erpro-license-refresh-queued:'.$license->id))->handle(app(ErproLicenseService::class));
        Http::assertSentCount(3);
        $this->assertFalse($org->hasFeature('conversations'), 'Explicit ERPRO denial must revoke immediately.');
        $this->assertStringNotContainsString('client_secret', DB::table('organization_licenses')->value('credentials'));
    }
}
