<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\DeliveryUncertainException;
use App\Services\Messaging\GovernorDecision;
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
use App\Services\Messaging\OutboundMessageSender;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\ConversationService;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

class MessageGovernorContextualMenusTest extends TestCase
{
    use RefreshDatabase;

    private ContextualMenuProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.enabled' => true, 'message_governor.enabled' => true,
            'message_governor.human_precedence.enabled' => true]);
        $this->provider = new ContextualMenuProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
    }

    public function test_four_consecutive_inbounds_keep_all_messages_but_send_one_equivalent_menu(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        foreach (['Ola', 'Preciso de ajuda', 'Por favor', 'Alguem?'] as $body) {
            app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, $body));
        }
        $this->dispatchPending($organization);
        $this->assertSame(4, $conversation->messages()->where('direction', 'inbound')->count());
        $this->assertSame(4, $conversation->messages()->where('direction', 'outbound')->count());
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame(3, $conversation->messages()->where('status', 'suppressed')->count());
    }

    public function test_old_menu_is_suppressed_after_valid_selection_and_confirmation_is_preserved(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, '1'));
        $this->dispatchPending($organization);
        $this->assertSame('suppressed', $menu->fresh()->status);
        $this->assertSame('context_obsolete', $menu->fresh()->governor_reason_code);
        $this->assertFalse((bool) data_get($conversation->fresh()->metadata, 'awaiting_department_selection'));
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_invalid_choice_can_recover_after_the_bounded_window(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $this->dispatchPending($organization);
        $this->travel(121)->seconds();
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, '???'));
        $this->dispatchPending($organization);
        $this->assertCount(2, $this->provider->sent);
        $this->travelBack();
    }

    public function test_invalid_feedback_after_sent_menu_is_legitimate_and_replayed_inbound_is_idempotent(): void
    {
        foreach (['off', 'shadow', 'enforce'] as $mode) {
            [$organization, $instance, $conversation] = $this->fixture();
            $instance->update(['settings' => array_merge($instance->settings ?? [], [
                'message_governor' => ['mode' => $mode, 'policies' => ['duplicate_suppression' => $mode]],
            ])]);
            $service = app(DepartmentSelectionService::class);
            $before = count($this->provider->sent);
            $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
            $this->dispatchPending($organization);
            $invalidInbound = $this->inbound($conversation, '???');
            $service->handleIncomingMessage($conversation->fresh(), $invalidInbound);
            $this->dispatchPending($organization);
            $feedback = $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->firstOrFail();
            $this->assertSame('sent', $feedback->status, $mode);
            $this->assertNotSame('shadow_would_suppress', $feedback->governor_reason_code, $mode);
            $service->handleIncomingMessage($conversation->fresh(), $invalidInbound);
            $this->dispatchPending($organization);
            $this->assertSame(2, $conversation->messages()->where('direction', 'outbound')->count(), $mode);
            $this->assertCount($before + 2, $this->provider->sent, $mode);
            $service->handleIncomingMessage($conversation->fresh(), $this->inbound($conversation, 'Ainda nao entendi'));
            $this->dispatchPending($organization);
            $this->assertCount($before + 3, $this->provider->sent, $mode);
        }
    }

    public function test_changed_options_invalidate_old_pending_menu_and_allow_the_updated_menu(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $old = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        Department::create(['organization_id' => $organization->id, 'name' => 'Financeiro', 'slug' => 'financeiro',
            'is_active' => true, 'is_public_entry' => true]);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, '?'));
        $this->dispatchPending($organization);
        $this->assertSame('context_obsolete', $old->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
        $this->assertStringContainsString('Financeiro', $conversation->messages()->where('status', 'sent')->firstOrFail()->body);
    }

    public function test_replayed_invalid_feedback_does_not_retry_an_uncertain_send(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $instance, $conversation] = $this->fixture();
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $this->provider->uncertain = true;
        $inbound = $this->inbound($conversation, '???');
        $service->handleIncomingMessage($conversation->fresh(), $inbound);
        $service->handleIncomingMessage($conversation->fresh(), $inbound);
        $feedback = $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->firstOrFail();
        $this->assertSame('sending', $feedback->status);
        $this->assertTrue((bool) data_get($feedback->payload, 'delivery_uncertain'));
        $this->assertSame(1, $feedback->send_attempts);
        $this->assertSame(1, $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->count());
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_same_menu_is_legitimate_after_a_new_reopen_lifecycle(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $this->dispatchPending($organization);
        $conversation->forceFill(['metadata' => DepartmentSelectionService::awaitingMetadata()])->save();
        $conversation->events()->create(['organization_id' => $organization->id, 'event_type' => 'conversation.reopened',
            'description' => 'Nova reabertura.']);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola de novo'));
        $this->dispatchPending($organization);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_menu_is_revalidated_after_claim_before_provider_when_department_changes(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        app(TenantContext::class)->run($organization->id, function () use ($conversation, $menu, $organization): void {
            $complete = app(OutboundMessageSender::class)->claim($menu);
            $newDepartment = Department::create(['organization_id' => $organization->id, 'name' => 'Outro',
                'slug' => 'outro', 'is_active' => true]);
            $conversation->update(['current_department_id' => $newDepartment->id]);
            $complete();
        });
        $this->assertSame('context_obsolete', $menu->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_policy_off_shadow_enforce_and_instance_isolation(): void
    {
        foreach (['off' => 2, 'shadow' => 2, 'enforce' => 1] as $mode => $expected) {
            [$organization, $instance, $conversation] = $this->fixture();
            $instance->update(['settings' => array_merge($instance->settings ?? [], [
                'message_governor' => ['mode' => $mode, 'policies' => ['duplicate_suppression' => $mode]],
            ])]);
            foreach (['Ola', '???'] as $body) {
                app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, $body));
            }
            $before = count($this->provider->sent);
            $this->dispatchPending($organization);
            $this->assertCount($before + $expected, $this->provider->sent, $mode);
            if ($mode === 'shadow') {
                $this->assertTrue($conversation->messages()->where('governor_reason_code', 'shadow_would_suppress')->exists());
            }
        }
    }

    public function test_two_tenants_and_instances_do_not_share_menu_reservations(): void
    {
        [$one, $instance, $conversation] = $this->fixture();
        [$two, $other, $otherConversation] = $this->fixture();
        foreach ([[$one, $conversation], [$two, $otherConversation]] as [$organization, $model]) {
            app(DepartmentSelectionService::class)->handleIncomingMessage($model, $this->inbound($model, 'Ola'));
            $this->dispatchPending($organization);
        }
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_contextual_routing_menu_is_held_on_evaluation_failure(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $this->app->instance(MessageGovernor::class, new class implements MessageGovernor
        {
            public function evaluate(OutboundMessageIntent $intent): GovernorDecision
            {
                throw new \RuntimeException('Injected context evaluation failure');
            }
        });
        try {
            $this->dispatchPending($organization);
            $this->fail('The failure must remain visible.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Injected context evaluation failure', $exception->getMessage());
        }
        $this->assertSame('pending', $menu->fresh()->status);
        $this->assertSame('evaluation_failed', $menu->fresh()->governor_status);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_explicit_sales_navigation_can_repeat_menu_but_replay_of_same_request_cannot(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $conversation->update(['metadata' => ['awaiting_sales_menu_choice' => true]]);
        $intents = app(OutboundIntentService::class);
        foreach ([null, 101, 101, 102] as $request) {
            $intents->createSystemText($conversation, "1. Produtos\n2. Atendente\n3. Status", OutboundMessageSource::Automation,
                OutboundMessagePurpose::Conversation, ['source' => 'sales_menu', 'event_type' => 'sales_menu.prompted',
                    'menu_request_id' => $request]);
        }
        $this->dispatchPending($organization);
        $this->assertCount(3, $this->provider->sent);
        $this->assertSame(1, $conversation->messages()->where('status', 'suppressed')->count());
    }

    public function test_uncertain_menu_is_not_replaced_by_an_equivalent_intent(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $this->provider->uncertain = true;
        $service = app(DepartmentSelectionService::class);
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        try {
            $this->dispatchPending($organization);
        } catch (DeliveryUncertainException) {
        }
        $service->handleIncomingMessage($conversation, $this->inbound($conversation, '???'));
        $this->dispatchPending($organization);
        $this->assertCount(1, $this->provider->sent);
        $this->assertTrue((bool) data_get($conversation->messages()->where('status', 'sending')->firstOrFail()->payload, 'delivery_uncertain'));
        $this->assertSame(1, $conversation->messages()->where('status', 'suppressed')->count());
    }

    public function test_late_producer_cannot_relabel_an_old_menu_with_the_current_selected_state(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $conversation->update(['metadata' => []]);
        $message = app(OutboundIntentService::class)->createSystemText($conversation, '1. Atendimento',
            OutboundMessageSource::Automation, OutboundMessagePurpose::Routing,
            ['source' => 'department_selection', 'event_type' => 'department_selection.invalid']);
        $this->dispatchPending($organization);
        $this->assertSame('context_obsolete', $message->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_assumption_cancels_contextual_menu_and_preserves_human_reply(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->actingAs($user)->post("/conversations/{$conversation->id}/assign")->assertRedirect();
        $human = app(OutboundIntentService::class)->createHumanText($conversation->fresh(), $user, 'Vou ajudar.');
        $this->dispatchPending($organization);
        $this->assertSame('human_precedence', $menu->fresh()->governor_reason_code);
        $this->assertSame('sent', $human->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_new_contact_characterization_and_real_reopen_preserve_existing_lifecycle(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        $conversation->update(['status' => 'closed', 'closed_at' => now()]);
        $reopened = app(ConversationService::class)->findOrCreateForIncomingMessage(
            $conversation->contact, $instance, ['body' => 'Voltei', 'received_at' => now()],
        );
        $this->assertSame($conversation->id, $reopened->id);
        $this->assertTrue((bool) data_get($reopened->metadata, 'awaiting_department_selection'));
        app(DepartmentSelectionService::class)->handleIncomingMessage($reopened, $this->inbound($reopened, 'Voltei'));
        $this->dispatchPending($organization);
        $this->assertCount(1, $this->provider->sent);

        $newContact = Contact::create(['organization_id' => $organization->id, 'name' => 'Novo', 'phone' => '5511888800000', 'is_active' => true]);
        $new = app(ConversationService::class)->findOrCreateForIncomingMessage(
            $newContact, $instance, ['body' => 'Ola', 'received_at' => now()],
        );
        // New eligible reception now reuses the existing dynamic selector.
        $this->assertTrue((bool) data_get($new->metadata, 'awaiting_department_selection'));
        $this->assertTrue(app(DepartmentSelectionService::class)->handleIncomingMessage($new, $this->inbound($new, 'Ola')));
    }

    public function test_duplicate_policy_kill_switch_preserves_delivery_even_for_obsolete_context(): void
    {
        [$organization, $instance, $conversation] = $this->fixture();
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $instance->update(['settings' => ['message_governor' => ['mode' => 'enforce', 'policies' => [
            'duplicate_suppression' => 'off', 'human_precedence' => 'off', 'cooldown' => 'off',
        ]]]]);
        $conversation->update(['metadata' => []]);
        $this->dispatchPending($organization);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_synchronous_producer_preserves_uncertain_transport_outcome_when_catching_exception(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $instance, $conversation] = $this->fixture();
        $this->provider->throwOnSend = true;
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $this->assertSame('sending', $menu->status);
        $this->assertTrue((bool) data_get($menu->payload, 'delivery_uncertain'));
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_synchronous_producer_preserves_governor_failure_for_controlled_recovery(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $instance, $conversation] = $this->fixture();
        $this->app->instance(MessageGovernor::class, new class implements MessageGovernor
        {
            public function evaluate(OutboundMessageIntent $intent): GovernorDecision
            {
                throw new \RuntimeException('Injected synchronous evaluation failure');
            }
        });
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $this->assertSame('pending', $menu->status);
        $this->assertSame('evaluation_failed', $menu->governor_status);
        $this->assertSame(1, data_get($menu->payload, 'governor_failure.attempts'));
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_generic_producer_failure_cannot_replace_a_recorded_canonical_hold(): void
    {
        config(['event_engine.enabled' => false]);
        [$organization, $instance, $conversation] = $this->fixture();
        DomainEvent::create(['organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'event_id' => (string) Str::uuid(), 'type' => 'internal.health', 'payload' => [],
            'deduplication_key' => 'prior-failed-probe', 'status' => 'failed']);
        $this->app->instance(MessageGovernor::class, new class implements MessageGovernor
        {
            public function evaluate(OutboundMessageIntent $intent): GovernorDecision
            {
                throw new \RuntimeException('Injected fallback evaluation failure');
            }
        });
        app(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $this->inbound($conversation, 'Ola'));
        $menu = $conversation->messages()->where('direction', 'outbound')->firstOrFail();
        $this->assertSame('pending', $menu->status);
        $this->assertSame('evaluation_failed', $menu->governor_status);
        $this->assertSame(1, data_get($menu->payload, 'governor_failure.attempts'));
        $this->assertCount(0, $this->provider->sent);
    }

    private function fixture(): array
    {
        $organization = Organization::create(['name' => 'Menus', 'is_active' => true, 'plan' => 'pro']);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'main-'.$organization->id, 'is_default' => true, 'is_public_entry' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Principal',
            'provider' => 'evolution_go', 'instance_key' => 'menu-'.$organization->id, 'status' => 'connected',
            'is_active' => true, 'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only']);
        GovernorScopeFixture::enableAll($organization, $instance);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Cliente',
            'phone' => '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT), 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'origin' => 'whatsapp', 'status' => 'waiting', 'opened_at' => now(),
            'metadata' => DepartmentSelectionService::awaitingMetadata()]);

        return [$organization, $instance, $conversation, $department];
    }

    private function inbound(Conversation $conversation, string $body): ConversationMessage
    {
        return $conversation->messages()->create(['organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id, 'department_id' => $conversation->current_department_id,
            'direction' => 'inbound', 'sender_type' => 'contact', 'message_type' => 'text', 'body' => $body,
            'status' => 'received', 'external_message_id' => 'menu-'.bin2hex(random_bytes(8))]);
    }

    private function dispatchPending(Organization $organization): void
    {
        app(TenantContext::class)->run($organization->id, function (): void {
            ConversationMessage::query()->where('direction', 'outbound')->where('status', 'pending')->orderBy('id')
                ->each(fn ($message) => app(OutboundDispatchService::class)->dispatch($message));
        });
    }
}

final class ContextualMenuProvider implements MessagingProvider
{
    public array $sent = [];

    public bool $uncertain = false;

    public bool $throwOnSend = false;

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        throw new \RuntimeException('Not used.');
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $this->sent[] = $message;

        if ($this->throwOnSend) {
            throw new \RuntimeException('Injected adapter disconnect');
        }

        if ($this->uncertain) {
            return new ProviderMessageResult(false, 504, null);
        }

        return new ProviderMessageResult(true, 200, 'menu-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
