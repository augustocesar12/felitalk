<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Events\EventSalesFlowService;
use App\Services\Messaging\Adapters\EvolutionAdapter;
use App\Services\Messaging\GovernorDecision;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\IncomingMessageProcessor;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessageGovernor;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\Payments\SalesMenuService;
use App\Services\WhatsApp\AutoReplyService;
use App\Services\WhatsApp\ConversationService;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Services\WhatsApp\InternalServiceFlowService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class FirstContactReceptionTest extends TestCase
{
    use RefreshDatabase;

    private ReceptionProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.enabled' => false, 'message_governor.enabled' => false,
            'message_governor.shadow_enabled' => false]);
        $this->provider = new ReceptionProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
    }

    public function test_new_contact_initializes_dynamic_reception_without_sending_during_creation(): void
    {
        [$organization, $instance, $contact] = $this->fixture();
        $conversation = $this->createIncoming($contact, $instance);
        $this->assertTrue((bool) data_get($conversation->metadata, 'awaiting_department_selection'));
        $this->assertSame(0, $conversation->messages()->count());
        $this->assertCount(0, $this->provider->sent);
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation));
        $this->assertCount(1, $this->provider->sent);
        $this->assertStringContainsString('*1.* Atendimento', $conversation->messages()->where('direction', 'outbound')->firstOrFail()->body);
    }

    public function test_duplicate_webhook_persists_one_inbound_and_one_reception_menu(): void
    {
        [, $instance, $contact] = $this->fixture();
        config(['services.evolution_go.webhook_secret' => 'reception-test']);
        $payload = ['instance' => $instance->instance_key, 'data' => [
            'key' => ['id' => 'RECEPTION-DUPLICATE', 'remoteJid' => $contact->phone.'@s.whatsapp.net', 'fromMe' => false],
            'message' => ['conversation' => 'Ola'], 'pushName' => 'Synthetic',
        ]];
        foreach ([1, 2] as $attempt) {
            $this->postJson('/webhooks/evolution-go', $payload, ['X-Webhook-Secret' => 'reception-test'])->assertOk();
        }
        $this->assertSame(1, ConversationMessage::where('direction', 'inbound')->count());
        $this->assertSame(1, ConversationMessage::where('direction', 'outbound')->count());
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_changed_options_can_be_represented_without_replaying_obsolete_initial_menu(): void
    {
        [$organization, $instance, $contact] = $this->fixture();
        GovernorScopeFixture::enableAll($organization, $instance);
        config(['event_engine.enabled' => true, 'message_governor.enabled' => true]);
        Queue::fake();
        $conversation = $this->createIncoming($contact, $instance);
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation));
        Department::create(['organization_id' => $organization->id, 'name' => 'Financeiro', 'slug' => 'changed',
            'is_active' => true, 'is_public_entry' => true]);
        $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '???'));
        app(TenantContext::class)->run($organization->id, function () use ($conversation): void {
            $conversation->messages()->where('direction', 'outbound')->orderBy('id')
                ->each(fn ($message) => app(OutboundDispatchService::class)->dispatch($message));
        });
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame(1, $conversation->messages()->where('governor_reason_code', 'context_obsolete')->count());
        $this->assertStringContainsString('Financeiro', $conversation->messages()->where('status', 'sent')->firstOrFail()->body);
    }

    public function test_disabled_external_unentitled_inactive_and_non_public_entries_do_not_initialize(): void
    {
        foreach (['disabled', 'external', 'unentitled', 'inactive', 'private', 'payments', 'events'] as $case) {
            [$organization, $instance, $contact, $department] = $this->fixture(
                $case === 'disabled' ? ['reopen_department_menu_enabled' => false] : [],
                match ($case) {
                    'external' => ['automation_engine' => 'external'],
                    'unentitled' => ['feature_overrides' => ['conversations' => false]],
                    default => [],
                });
            if ($case === 'inactive') {
                $instance->update(['is_active' => false]);
            }
            if ($case === 'private') {
                $department->update(['is_public_entry' => false]);
            }
            if ($case === 'payments') {
                $department->update(['payment_enabled' => true]);
            }
            if ($case === 'events') {
                $department->update(['event_table_sales_enabled' => true]);
            }
            $conversation = $this->createIncoming($contact, $instance->fresh());
            $this->assertFalse((bool) data_get($conversation->metadata, 'awaiting_department_selection'), $case);
        }
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_shortcuts_keep_internal_flow_and_do_not_initialize_external_reception(): void
    {
        foreach (['/etec', '/interno', '/professor'] as $shortcut) {
            [, $instance, $contact] = $this->fixture(['internal_service_enabled' => true]);
            $conversation = $this->createIncoming($contact, $instance, $shortcut);
            $this->assertFalse((bool) data_get($conversation->metadata, 'awaiting_department_selection'));
            $message = $this->inbound($conversation, $shortcut);
            app(IncomingMessageProcessor::class)->process($message, []);
            $this->assertTrue((bool) data_get($conversation->fresh()->metadata, 'awaiting_internal_registration'));
            $this->assertSame(0, $conversation->messages()->where('payload->source', 'department_selection')->count());
        }
    }

    public function test_processor_sends_only_dynamic_menu_not_auto_reply_and_keeps_public_order(): void
    {
        [$organization, $instance, $contact] = $this->fixture(['auto_reply_enabled' => true]);
        Department::create(['organization_id' => $organization->id, 'name' => 'Primeiro', 'slug' => 'first',
            'is_active' => true, 'is_public_entry' => true, 'sort_order' => -1]);
        Department::create(['organization_id' => $organization->id, 'name' => 'Privado', 'slug' => 'private',
            'is_active' => true, 'is_public_entry' => false]);
        $conversation = $this->createIncoming($contact, $instance);
        app(IncomingMessageProcessor::class)->process($this->inbound($conversation), []);
        $this->assertCount(1, $this->provider->sent);
        $body = $conversation->messages()->where('direction', 'outbound')->firstOrFail()->body;
        $this->assertStringContainsString("*1.* Primeiro\n*2.* Atendimento", $body);
        $this->assertStringNotContainsString('Privado', $body);
        $this->assertSame(0, $conversation->messages()->where('payload->source', 'auto_reply')->count());
    }

    public function test_four_queued_inbounds_reuse_one_initial_intent_in_all_modes(): void
    {
        foreach (['off', 'shadow', 'enforce'] as $mode) {
            [$organization, $instance, $contact] = $this->fixture();
            GovernorScopeFixture::enableAll($organization, $instance);
            config(['message_governor.enabled' => $mode === 'enforce', 'message_governor.shadow_enabled' => $mode === 'shadow',
                'event_engine.enabled' => true]);
            Queue::fake();
            $conversation = $this->createIncoming($contact, $instance->fresh());
            foreach (['Ola', 'Ajuda', 'Por favor', 'Alguem?'] as $body) {
                app(IncomingMessageProcessor::class)->process($this->inbound($conversation->fresh(), $body), []);
            }
            $this->assertSame(4, $conversation->messages()->where('direction', 'inbound')->count());
            $this->assertSame(1, $conversation->messages()->where('direction', 'outbound')->count(), $mode);
            $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
            $before = count($this->provider->sent);
            app(TenantContext::class)->run($organization->id, fn () => app(OutboundDispatchService::class)->dispatch($menu));
            $this->assertCount($before + 1, $this->provider->sent, $mode);
        }
    }

    public function test_two_stale_producers_share_first_prompt_key_even_after_it_was_sent(): void
    {
        [, $instance, $contact] = $this->fixture();
        $conversation = $this->createIncoming($contact, $instance);
        $stale = $conversation->fresh();
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation));
        app(DepartmentSelectionService::class)->handleIncomingMessage($stale, $this->inbound($stale));
        $this->assertSame(1, $conversation->messages()->where('direction', 'outbound')->count());
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_valid_and_invalid_selection_after_delivery_remain_legitimate(): void
    {
        [, $instance, $contact] = $this->fixture();
        $conversation = $this->createIncoming($contact, $instance);
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation));
        $initial = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '???'));
        $this->assertCount(2, $this->provider->sent);
        $invalid = $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->firstOrFail();
        $this->assertNotSame($initial->idempotency_key, $invalid->idempotency_key);
        $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
        $this->assertFalse((bool) data_get($conversation->fresh()->metadata, 'awaiting_department_selection'));
        $this->assertNull(data_get($conversation->fresh()->metadata, 'department_selection_reception_cycle'));
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_open_and_reopened_lifecycles_do_not_reuse_the_initial_identity(): void
    {
        [, $instance, $contact, $department] = $this->fixture();
        $conversation = $this->createIncoming($contact, $instance);
        $cycle = $conversation->metadata['department_selection_reception_cycle'];
        $this->assertSame($cycle, $this->createIncoming($contact, $instance)->metadata['department_selection_reception_cycle']);
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation));
        $conversation->update(['status' => 'closed', 'closed_at' => now()]);
        $reopened = $this->createIncoming($contact, $instance);
        $this->assertSame($conversation->id, $reopened->id);
        $this->assertNotEmpty(data_get($reopened->metadata, 'department_selection_reception_cycle'));
        $this->assertNotSame($cycle, data_get($reopened->metadata, 'department_selection_reception_cycle'));
        app(DepartmentSelectionService::class)->handleIncomingMessage($reopened, $this->inbound($reopened));
        $this->assertCount(2, $this->provider->sent);
        $reopened->update(['status' => 'closed', 'closed_at' => now()->subHours(25)]);
        $new = $this->createIncoming($contact, $instance);
        $this->assertNotSame($conversation->id, $new->id);
        $this->assertNotSame($cycle, $new->metadata['department_selection_reception_cycle']);
        $new->update(['status' => 'closed', 'closed_at' => now()]);
        $outbound = app(ConversationService::class)->findOrCreateForOutgoingMessage($contact, $instance, $department);
        $this->assertSame($new->id, $outbound->id);
        $this->assertNull(data_get($outbound->metadata, 'department_selection_reception_cycle'));
        // Existing outbound reopen preserves its existing selection state;
        // only the new reception identity must not survive into that cycle.
    }

    public function test_uncertain_and_pre_provider_failures_cannot_be_replaced_by_new_inbounds(): void
    {
        foreach (['uncertain', 'evaluation'] as $failure) {
            [$organization, $instance, $contact] = $this->fixture();
            $conversation = $this->createIncoming($contact, $instance);
            $stale = $conversation->fresh();
            $this->provider->uncertain = $failure === 'uncertain';
            if ($failure === 'evaluation') {
                GovernorScopeFixture::enableAll($organization, $instance);
                config(['message_governor.enabled' => true]);
                $this->app->instance(MessageGovernor::class, new class implements MessageGovernor
                {
                    public function evaluate(OutboundMessageIntent $intent): GovernorDecision
                    {
                        throw new \RuntimeException('Injected evaluation failure');
                    }
                });
            }
            $service = app(DepartmentSelectionService::class);
            $service->handleIncomingMessage($conversation, $this->inbound($conversation));
            $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
            $snapshot = $menu->only(['status', 'governor_status', 'payload', 'send_attempts']);
            $before = count($this->provider->sent);
            $service->handleIncomingMessage($stale, $this->inbound($stale));
            $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '???'));
            $this->assertSame(1, $conversation->messages()->where('direction', 'outbound')->count(), $failure.' '.json_encode($snapshot));
            $this->assertCount($before, $this->provider->sent);
            $this->assertSame($snapshot, $menu->fresh()->only(array_keys($snapshot)));
            $this->assertSame($failure === 'uncertain' ? 'sending' : 'pending', $menu->fresh()->status);
        }
    }

    public function test_channels_and_tenants_have_distinct_reception_identities_and_cross_tenant_contact_is_rejected(): void
    {
        [$organization, $instance, $contact] = $this->fixture();
        $one = $this->createIncoming($contact, $instance);
        $otherInstance = $instance->replicate();
        $otherInstance->instance_key = 'another-channel';
        $otherInstance->save();
        // A different provider account must not reuse the old conversation.
        $otherInstance->update(['phone_number' => '5511777700000']);
        $instance->update(['phone_number' => '5511666600000']);
        $two = $this->createIncoming($contact, $otherInstance);
        $this->assertNotSame($one->id, $two->id);
        $this->assertNotSame($one->metadata['department_selection_reception_cycle'], $two->metadata['department_selection_reception_cycle']);
        [, $foreignInstance, $foreignContact] = $this->fixture();
        $three = $this->createIncoming($foreignContact, $foreignInstance);
        foreach ([$one, $two, $three] as $conversation) {
            app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation));
        }
        $this->assertCount(3, $this->provider->sent);
        $this->expectException(\RuntimeException::class);
        $this->createIncoming($contact, $foreignInstance);
    }

    public function test_reduced_reception_sends_sector_message_instead_of_default_confirmation_in_all_modes(): void
    {
        foreach (['off', 'shadow', 'enforce'] as $mode) {
            foreach ([false, true] as $reduce) {
                [$org, $instance, $contact, $department] = $this->fixture([
                    'reduce_redundant_reception_messages' => $reduce,
                ]);
                GovernorScopeFixture::enableAll($org, $instance);
                config(['message_governor.enabled' => $mode === 'enforce',
                    'message_governor.shadow_enabled' => $mode === 'shadow',
                    'message_governor.human_precedence.enabled' => true, 'message_governor.cooldown.enabled' => true]);
                $department->update(['initial_message' => 'Informe o assunto para o setor.']);
                $conversation = $this->createIncoming($contact, $instance);
                $service = app(DepartmentSelectionService::class);
                $service->handleIncomingMessage($conversation, $this->inbound($conversation));
                $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
                $outbound = $conversation->messages()->where('direction', 'outbound')->get();
                $this->assertCount($reduce ? 2 : 3, $outbound, $mode);
                $this->assertCount($reduce ? 0 : 1, $outbound->filter(fn ($m) => data_get($m->payload, 'event_type') === 'department_selection.confirmed'));
                $this->assertCount(1, $outbound->where('body', 'Informe o assunto para o setor.'));
                $this->assertFalse((bool) data_get($conversation->fresh()->metadata, 'awaiting_department_selection'));
                $before = $outbound->count();
                $this->travel(361)->minutes();
                app(AutoReplyService::class)->sendForIncomingMessage($conversation->fresh(), $this->inbound($conversation, 'Preciso de ajuda'), []);
                $this->travelBack();
                $this->assertSame($before + ($reduce ? 0 : 1), $conversation->messages()->where('direction', 'outbound')->count(), $mode.' reduce='.(int) $reduce);
            }
        }
    }

    public function test_reduced_reception_preserves_fallback_and_custom_confirmation(): void
    {
        foreach ([false, true] as $custom) {
            [, $instance, $contact, $department] = $this->fixture([
                'reduce_redundant_reception_messages' => true,
                ...($custom ? ['reopen_department_confirmation_message' => 'Guarde seu protocolo de atendimento.'] : []),
            ]);
            if ($custom) {
                $department->update(['initial_message' => 'Informe o assunto.']);
            }
            $conversation = $this->createIncoming($contact, $instance);
            $service = app(DepartmentSelectionService::class);
            $service->handleIncomingMessage($conversation, $this->inbound($conversation));
            $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
            $outbound = $conversation->messages()->where('direction', 'outbound')->get();
            $this->assertCount($custom ? 3 : 2, $outbound);
            $this->assertCount(1, $outbound->filter(fn ($m) => data_get($m->payload, 'event_type') === 'department_selection.confirmed'));
            if ($custom) {
                $this->assertCount(1, $outbound->where('body', 'Guarde seu protocolo de atendimento.'));
            }
        }
    }

    public function test_reduced_reception_preserves_commercial_prompt_without_extra_confirmation(): void
    {
        foreach (['events', 'sales'] as $flow) {
            [, $instance, $contact] = $this->fixture(['reduce_redundant_reception_messages' => true]);
            $conversation = $this->createIncoming($contact, $instance);
            $events = \Mockery::mock(EventSalesFlowService::class);
            $events->shouldReceive('promptIfEligible')->once()->andReturn($flow === 'events');
            $this->app->instance(EventSalesFlowService::class, $events);
            $sales = \Mockery::mock(SalesMenuService::class);
            if ($flow === 'sales') {
                $sales->shouldReceive('promptMenuIfEligible')->once()->withArgs(fn ($c, $m, $force) => $force === true)->andReturn(true);
            } else {
                $sales->shouldNotReceive('promptMenuIfEligible');
            }
            $this->app->instance(SalesMenuService::class, $sales);
            $service = app(DepartmentSelectionService::class);
            $service->handleIncomingMessage($conversation, $this->inbound($conversation));
            $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
            $this->assertSame(1, $conversation->messages()->where('direction', 'outbound')->count());
        }
    }

    public function test_reception_reduction_keeps_uncertain_sector_intent_without_fallback_or_new_greeting(): void
    {
        [, $instance, $contact, $department] = $this->fixture(['reduce_redundant_reception_messages' => true]);
        $department->update(['initial_message' => 'Detalhe sua solicitacao.']);
        $conversation = $this->createIncoming($contact, $instance);
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation));
        $this->provider->uncertain = true;
        $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
        $snapshot = $conversation->messages()->where('body', 'Detalhe sua solicitacao.')->firstOrFail()->only(['status', 'payload', 'send_attempts']);
        $this->travel(361)->minutes();
        app(AutoReplyService::class)->sendForIncomingMessage($conversation->fresh(), $this->inbound($conversation, 'Ola?'), []);
        $this->travelBack();
        $this->assertSame($snapshot, $conversation->messages()->where('body', 'Detalhe sua solicitacao.')->firstOrFail()->only(array_keys($snapshot)));
        $this->assertCount(2, $this->provider->sent);
        $this->assertSame(2, $conversation->messages()->where('direction', 'outbound')->count());
        $this->assertSame('sending', $conversation->messages()->where('body', 'Detalhe sua solicitacao.')->firstOrFail()->status);
    }

    public function test_reduced_reception_does_not_replace_a_sector_intent_waiting_for_dispatch(): void
    {
        [, $instance, $contact, $department] = $this->fixture(['reduce_redundant_reception_messages' => true]);
        $department->update(['initial_message' => 'Detalhe seu pedido.']);
        $conversation = $this->createIncoming($contact, $instance);
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation));
        config(['event_engine.enabled' => true]);
        Queue::fake();
        $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, '1'));
        $sector = $conversation->messages()->where('body', 'Detalhe seu pedido.')->firstOrFail();
        $this->assertSame('pending', $sector->status);
        $this->travel(361)->minutes();
        app(AutoReplyService::class)->sendForIncomingMessage($conversation->fresh(), $this->inbound($conversation), []);
        $this->travelBack();
        $this->assertSame(2, $conversation->messages()->where('direction', 'outbound')->count());
        $this->assertSame('pending', $sector->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_reception_reduction_resets_on_reopen_and_is_isolated_by_instance(): void
    {
        [, $instance, $contact] = $this->fixture(['reduce_redundant_reception_messages' => true, 'reopen_department_menu_enabled' => false]);
        $conversation = $this->createIncoming($contact, $instance);
        $conversation->events()->create(['organization_id' => $conversation->organization_id,
            'event_type' => 'conversation.department_selected', 'description' => 'Selected']);
        app(AutoReplyService::class)->sendForIncomingMessage($conversation, $this->inbound($conversation), []);
        $this->assertCount(0, $this->provider->sent);
        $conversation->events()->create(['organization_id' => $conversation->organization_id,
            'event_type' => 'conversation.reopened', 'description' => 'Reopened']);
        app(AutoReplyService::class)->sendForIncomingMessage($conversation->fresh(), $this->inbound($conversation), []);
        $this->assertCount(1, $this->provider->sent);
        [$org, $legacy, $contact] = $this->fixture(['reopen_department_menu_enabled' => false]);
        $conversation = $this->createIncoming($contact, $legacy);
        $conversation->events()->create(['organization_id' => $org->id,
            'event_type' => 'conversation.department_selected', 'description' => 'Selected']);
        app(AutoReplyService::class)->sendForIncomingMessage($conversation, $this->inbound($conversation), []);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_reduced_internal_reception_preserves_sector_message(): void
    {
        [, $instance, $contact, $department] = $this->fixture([
            'reduce_redundant_reception_messages' => true, 'internal_service_enabled' => true,
        ]);
        $department->update(['is_internal_entry' => true, 'initial_message' => 'Descreva seu pedido interno.']);
        $conversation = $this->createIncoming($contact, $instance);
        $conversation->update(['metadata' => ['awaiting_internal_department_selection' => true]]);
        app(InternalServiceFlowService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, '1'));
        $outbound = $conversation->messages()->where('direction', 'outbound')->get();
        $this->assertCount(1, $outbound);
        $this->assertSame('Descreva seu pedido interno.', $outbound->first()->body);
    }

    private function fixture(array $settings = [], array $organizationSettings = []): array
    {
        $organization = Organization::create(['name' => 'Reception', 'is_active' => true,
            'plan' => 'pro', 'settings' => $organizationSettings]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'reception-'.$organization->id, 'is_active' => true, 'is_default' => true, 'is_public_entry' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Reception',
            'provider' => 'evolution_go', 'instance_key' => 'reception-'.$organization->id, 'is_active' => true,
            'status' => 'connected', 'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only', 'settings' => $settings]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'New',
            'phone' => '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT), 'is_active' => true]);

        return [$organization, $instance, $contact, $department];
    }

    private function createIncoming(Contact $contact, WhatsappInstance $instance, string $body = 'Ola'): Conversation
    {
        return app(ConversationService::class)->findOrCreateForIncomingMessage($contact, $instance,
            ['body' => $body, 'received_at' => now()]);
    }

    private function inbound(Conversation $conversation, string $body = 'Ola'): ConversationMessage
    {
        return $conversation->messages()->create(['organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id, 'direction' => 'inbound',
            'sender_type' => 'contact', 'message_type' => 'text', 'body' => $body, 'status' => 'received',
            'external_message_id' => 'reception-'.bin2hex(random_bytes(8))]);
    }
}

final class ReceptionProvider implements MessagingProvider
{
    public array $sent = [];

    public bool $uncertain = false;

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        return app(EvolutionAdapter::class)->parseInbound($payload);
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $this->sent[] = $message;

        return $this->uncertain ? new ProviderMessageResult(false, 504, null)
            : new ProviderMessageResult(true, 200, 'reception-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
