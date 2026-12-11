<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\ConversationAutomationState;
use App\Services\Messaging\DeterministicMessageGovernor;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\GovernorConfigurationWriter;
use App\Services\Messaging\GovernorEvaluationContext;
use App\Services\Messaging\GovernorMode;
use App\Services\Messaging\GovernorPolicyId;
use App\Services\Messaging\GovernorScopeResolver;
use App\Services\Messaging\HumanPrecedencePolicy;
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
use App\Services\Messaging\OutboundMessageSender;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MessageGovernorScopedActivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guided_prompts_are_distinct_by_turn_and_obsolete_after_progress(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Guided repeated prompt');
        $this->enableDuplicate($organization, $instance);
        $create = function (int $version) use ($organization, $instance, $conversation): array {
            $incoming = ConversationMessage::create([
                'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id, 'whatsapp_instance_id' => $instance->id,
                'direction' => 'inbound', 'sender_type' => 'contact', 'message_type' => 'text',
                'contact_phone' => $conversation->contact->phone, 'body' => 'Resposta incompleta',
                'status' => 'received', 'received_at' => now(),
            ]);
            $conversation->forceFill(['requires_human' => false, 'bot_enabled' => true, 'metadata' => [
                'guided_scheduling' => ['stage' => 'group_intake', 'version' => $version,
                    'last_message_id' => $incoming->id, 'group' => ['status' => 'collecting', 'step' => 'service', 'active_index' => 0]],
            ]])->save();
            $outbound = app(OutboundIntentService::class);
            $make = fn () => $outbound->createSystemText($conversation, 'Para você, posso considerar Cabelo?',
                OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
                ['source' => 'guided_scheduling', 'incoming_message_id' => $incoming->id],
                idempotencyKey: 'guided-scheduling:'.$conversation->id.':'.$incoming->id);

            return [$make(), $make()];
        };
        [$first, $replay] = $create(1);
        $this->assertSame($first->id, $replay->id);
        $this->assertSame('guided_prompt', data_get($first->payload, 'contextual_identity.family'));
        $dispatch = fn ($message) => app(TenantContext::class)->run($organization->id,
            fn () => app(OutboundDispatchService::class)->dispatch($message));
        $dispatch($first);
        $this->assertSame('sent', $first->fresh()->status);
        [$second] = $create(2);
        $dispatch($second);
        $this->assertSame('sent', $second->fresh()->status);
        [$obsolete] = $create(3);
        [$current] = $create(4);
        $dispatch($obsolete);
        $this->assertSame('suppressed', $obsolete->fresh()->status);
        $this->assertSame('context_obsolete', $obsolete->fresh()->governor_reason_code);
        $dispatch($current);
        $this->assertSame('sent', $current->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_guided_handoff_notice_is_limited_to_current_unassigned_turn(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Guided handoff notice');
        $incoming = ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id, 'whatsapp_instance_id' => $instance->id,
            'direction' => 'inbound', 'sender_type' => 'contact', 'message_type' => 'text',
            'contact_phone' => $conversation->contact->phone, 'body' => 'Nome declarado',
            'status' => 'received', 'received_at' => now(),
        ]);
        $outbound = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Resumo para revisão', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
            ['source' => 'guided_scheduling', 'incoming_message_id' => $incoming->id],
        );
        $state = ['stage' => 'group_intake', 'version' => 8, 'last_message_id' => $incoming->id, 'handoff' => true,
            'group' => ['status' => 'awaiting_human', 'step' => 'complete'],
            'handoff_notice' => ['message_id' => $outbound->id, 'incoming_message_id' => $incoming->id,
                'context_version' => 8, 'body_hash' => hash('sha256', $outbound->body), 'expires_at' => now()->addMinutes(5)->timestamp]];
        $conversation->forceFill(['metadata' => ['guided_scheduling' => $state], 'requires_human' => true, 'bot_enabled' => false])->save();
        $intent = OutboundMessageIntent::fromMessage($outbound);
        $policy = app(HumanPrecedencePolicy::class);
        $context = new GovernorEvaluationContext($conversation->fresh(), ConversationAutomationState::HumanPending);
        $this->assertTrue($policy->appliesTo($intent));
        $this->assertNull($policy->evaluate($intent, $context));
        $this->assertSame('verified_guided_handoff_notice', $context->metadata['policy_exemptions']['human_precedence']);
        $other = app(OutboundIntentService::class)->createSystemText(
            $conversation, $outbound->body, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
            ['source' => 'guided_scheduling', 'human_precedence_exempt' => true],
        );
        $this->assertNotNull($policy->evaluate(OutboundMessageIntent::fromMessage($other), $context));
        $this->assertNotNull($policy->evaluate($intent, new GovernorEvaluationContext($conversation->fresh(), ConversationAutomationState::HumanActive)));
        $this->assertNotNull($policy->evaluate($intent, new GovernorEvaluationContext($conversation->fresh(), ConversationAutomationState::Closed)));
        $this->travel(6)->minutes();
        $this->assertNotNull($policy->evaluate($intent, $context));
    }

    public function test_enforce_evaluation_exception_does_not_send_automation(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Fault enforce');
        $this->enableDuplicate($organization, $instance);
        $this->change('policy', GovernorMode::Enforce, null, null, GovernorPolicyId::HumanPrecedence);
        $this->change('policy', GovernorMode::Enforce, $organization->id, null, GovernorPolicyId::HumanPrecedence);
        $this->change('policy', GovernorMode::Enforce, $organization->id, $instance->id, GovernorPolicyId::HumanPrecedence);
        config(['message_governor.deduplication.windows.automation.conversation' => 0]);
        $this->assertSame('enforce', app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::HumanPrecedence)->value);
        $this->app->instance(MessageGovernor::class, \Mockery::mock(MessageGovernor::class, function ($mock): void {
            $mock->shouldReceive('evaluate')->andThrow(new RuntimeException('Injected policy failure'));
        }));
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Fault probe', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($message));
        } catch (RuntimeException) {
            // A pre-provider failure may surface to the durable event engine.
        }
        $this->assertSame('pending', $message->fresh()->status);
        $this->assertSame('policy_evaluation_failed', $message->fresh()->governor_reason_code);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_scope_resolution_distinguishes_off_missing_invalid_and_read_failure(): void
    {
        [$organization, $instance] = $this->fixture('Resolution states');
        $resolver = app(GovernorScopeResolver::class);
        $this->assertSame('absent_configuration', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
        $this->enableDuplicate($organization, $instance);
        $this->assertSame('resolved', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
        $this->change('instance', GovernorMode::Off, $organization->id, $instance->id);
        $this->assertSame('explicit_off', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
            ->update(['value' => json_encode(['mode' => 'broken'], JSON_THROW_ON_ERROR)]);
        $this->assertSame('explicit_off', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
        $instance->forceFill(['settings' => ['message_governor' => ['mode' => 'broken']]])->save();
        $this->assertSame('invalid_configuration', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
        Schema::drop('platform_settings');
        $this->assertSame('read_failed', $resolver->resolveScope($organization->id, $instance->id)->resolutionStatus);
    }

    public function test_shadow_policy_exception_is_observed_without_simulated_suppression(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Fault shadow');
        $this->enableDuplicate($organization, $instance);
        $this->change('instance', GovernorMode::Shadow, $organization->id, $instance->id);
        $this->app->instance(MessageGovernor::class, \Mockery::mock(MessageGovernor::class, function ($mock): void {
            $mock->shouldReceive('evaluate')->andThrow(new RuntimeException('Injected shadow failure'));
        }));
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Shadow fault', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($message));
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame('shadow_evaluation_failed', $message->fresh()->governor_reason_code);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_failed_pre_provider_event_can_be_replayed_once_after_recovery(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Durable recovery');
        $this->enableDuplicate($organization, $instance);
        $this->app->instance(MessageGovernor::class, \Mockery::mock(MessageGovernor::class, function ($mock): void {
            $mock->shouldReceive('evaluate')->andThrow(new RuntimeException('Injected policy outage'));
        }));
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Recover me', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        $event = app(DomainEventBus::class)->record($organization->id, $conversation->id,
            'message.send_requested', ['message_id' => $message->id], 'fault-test:'.$message->id);
        try {
            (new ProcessDomainEvent($event->id, $organization->id))->handle();
        } catch (RuntimeException) {
        }
        $this->assertSame('failed', $event->fresh()->status);
        $this->assertSame('pending', $message->fresh()->status);
        $this->assertSame(0, $message->fresh()->send_attempts);
        $this->assertSame(0, $this->artisan('messaging:resolve', ['id' => $event->id, 'action' => 'retry'])->run());
        $this->app->bind(MessageGovernor::class, DeterministicMessageGovernor::class);
        (new ProcessDomainEvent($event->id, $organization->id))->handle();
        $this->assertSame('completed', $event->fresh()->status);
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame(1, $this->artisan('messaging:resolve', ['id' => $event->id, 'action' => 'retry'])->run());
    }

    public function test_evaluation_fault_respects_explicit_off_human_and_transactional_exemptions(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Exempt categories');
        $this->enableDuplicate($organization, $instance);
        $this->app->instance(MessageGovernor::class, \Mockery::mock(MessageGovernor::class, function ($mock): void {
            $mock->shouldReceive('evaluate')->andThrow(new RuntimeException('Injected policy failure'));
        }));
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin']);
        $human = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Human response');
        $transactional = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Receipt', OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional,
            ['source' => 'payment_flow', 'event_type' => 'payment.confirmed'],
        );
        $routing = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Routing', OutboundMessageSource::System, OutboundMessagePurpose::Routing,
        );
        $critical = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Critical', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
            priority: OutboundMessagePriority::Critical,
        );
        foreach ([$human, $transactional, $routing] as $message) {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($message));
            $this->assertSame('sent', $message->fresh()->status);
        }
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($critical));
        } catch (RuntimeException) {
        }
        $this->assertSame('pending', $critical->fresh()->status);
        $this->assertSame('evaluation_failed', $critical->fresh()->governor_status);
        $this->change('instance', GovernorMode::Off, $organization->id, $instance->id);
        $off = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'OFF automation', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($off));
        $this->assertSame('sent', $off->fresh()->status);
        $this->assertCount(4, $this->provider->sent);
    }

    public function test_invalid_configuration_holds_eligible_automation_without_provider_call(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Invalid config hold');
        $this->enableDuplicate($organization, $instance);
        $instance->forceFill(['settings' => ['message_governor' => ['mode' => 'broken']]])->save();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Automation', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($message));
        } catch (\LogicException) {
        }
        $this->assertSame('pending', $message->fresh()->status);
        $this->assertSame('policy_evaluation_failed', $message->fresh()->governor_reason_code);
        $this->assertSame('scope_resolution_failed', data_get($message->fresh()->payload, 'governor_failure.stage'));
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_pre_provider_retry_is_bounded_and_exhaustion_requires_operator_review(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Bounded recovery');
        $this->enableDuplicate($organization, $instance);
        $this->app->instance(MessageGovernor::class, \Mockery::mock(MessageGovernor::class, function ($mock): void {
            $mock->shouldReceive('evaluate')->andThrow(new RuntimeException('Persistent outage'));
        }));
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Still failing', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        $event = app(DomainEventBus::class)->record($organization->id, $conversation->id,
            'message.send_requested', ['message_id' => $message->id], 'exhaust-test:'.$message->id);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                (new ProcessDomainEvent($event->id, $organization->id))->handle();
            } catch (RuntimeException) {
            }
            $this->assertSame('failed', $event->fresh()->status);
            $this->assertSame($attempt, data_get($message->fresh()->payload, 'governor_failure.attempts'));
            if ($attempt === 1) {
                $this->assertSame(0, $this->artisan('messaging:resolve', ['id' => $event->id, 'action' => 'retry'])->run());
            }
        }
        $this->assertSame('policy_evaluation_exhausted', $message->fresh()->governor_reason_code);
        $this->assertSame(1, $this->artisan('messaging:resolve', ['id' => $event->id, 'action' => 'retry'])->run());
        $this->assertSame('pending', $message->fresh()->status);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_scope_failure_at_safety_revalidation_restores_claim_without_provider_call(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Safety fault');
        $this->enableDuplicate($organization, $instance);
        $instance->forceFill(['settings' => ['message_governor' => ['mode' => 'broken']]])->save();
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Safety fault', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundMessageSender::class)->send($message));
        } catch (\LogicException) {
        }
        $this->assertSame('pending', $message->fresh()->status);
        $this->assertSame('evaluation_failed', $message->fresh()->governor_status);
        $this->assertSame('safety_revalidation_failed', data_get($message->fresh()->payload, 'governor_failure.stage'));
        $this->assertSame(1, $message->fresh()->send_attempts);
        $this->assertCount(0, $this->provider->sent);
    }

    private ScopedRecordingProvider $provider;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'event_engine.enabled' => true,
            'event_engine.connection' => 'database',
            'message_governor.enabled' => true,
            'message_governor.shadow_enabled' => false,
            'message_governor.human_precedence.enabled' => true,
            'message_governor.cooldown.enabled' => true,
        ]);
        Queue::fake();
        $this->provider = new ScopedRecordingProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$this->provider]));
        $this->actor = User::factory()->create(['is_active' => true]);
        $this->actor->forceFill(['is_platform_admin' => true])->save();
    }

    public function test_unconfigured_tenant_is_off_even_with_legacy_global_flag_true(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Unconfigured');
        $this->assertSame('off', app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id)->mode->value);

        $first = $this->send($conversation, 'Same automatic text');
        $second = $this->send($conversation, 'Same automatic text');

        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('sent', $second->fresh()->status);
        $this->assertSame('governor_disabled', $second->fresh()->governor_reason_code);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_tenants_are_isolated_through_real_dispatch_and_durable_events(): void
    {
        [$enabled, $instance, $conversation] = $this->fixture('Enabled');
        [$unconfigured, , $otherConversation] = $this->fixture('Unconfigured');
        $this->enableDuplicate($enabled, $instance);

        $first = $this->sendThroughEvent($enabled, $conversation, 'Repeated');
        $second = $this->sendThroughEvent($enabled, $conversation, 'Repeated');
        $third = $this->sendThroughEvent($unconfigured, $otherConversation, 'Repeated');
        $fourth = $this->sendThroughEvent($unconfigured, $otherConversation, 'Repeated');

        $this->assertSame('sent', $first->fresh()->status);
        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertSame('sent', $third->fresh()->status);
        $this->assertSame('sent', $fourth->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_two_instances_have_independent_modes_and_specific_off_wins(): void
    {
        [$organization, $firstInstance, $firstConversation] = $this->fixture('Two instances');
        $this->enableDuplicate($organization, $firstInstance);
        $secondInstance = WhatsappInstance::create([
            'organization_id' => $organization->id,
            'name' => 'Secondary',
            'provider' => 'evolution_go',
            'instance_key' => 'secondary-'.$organization->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'test-only',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $secondConversation = Conversation::create([
            'organization_id' => $organization->id,
            'contact_id' => $firstConversation->contact_id,
            'whatsapp_instance_id' => $secondInstance->id,
            'current_department_id' => $firstConversation->current_department_id,
            'origin' => 'whatsapp',
            'status' => 'waiting',
            'opened_at' => now(),
        ]);
        $this->change('instance', GovernorMode::Off, $organization->id, $secondInstance->id);

        $this->send($firstConversation, 'Repeated');
        $suppressed = $this->send($firstConversation, 'Repeated');
        $this->send($secondConversation, 'Repeated');
        $allowed = $this->send($secondConversation, 'Repeated');

        $this->assertSame('suppressed', $suppressed->fresh()->status);
        $this->assertSame('sent', $allowed->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_shadow_logs_a_would_suppress_decision_but_sends_both_messages(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Shadow');
        $this->enableDuplicate($organization, $instance);
        $this->change('instance', GovernorMode::Shadow, $organization->id, $instance->id);

        $this->send($conversation, 'Repeated');
        $second = $this->send($conversation, 'Repeated');

        $this->assertSame('sent', $second->fresh()->status);
        $this->assertSame('shadow_would_suppress', $second->fresh()->governor_reason_code);
        $this->assertSame('shadow', $second->fresh()->payload['governor_resolution']['mode']);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_global_tenant_instance_and_policy_kill_switches_are_seen_by_existing_services(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Switches');
        $this->enableDuplicate($organization, $instance);
        $dispatch = app(OutboundDispatchService::class);
        $resolver = app(GovernorScopeResolver::class);
        $this->assertSame('enforce', $resolver->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);

        $this->send($conversation, 'Repeated', $dispatch);
        $suppressed = $this->send($conversation, 'Repeated', $dispatch);
        $this->assertSame('suppressed', $suppressed->fresh()->status);

        foreach ([
            ['policy', null, GovernorPolicyId::DuplicateSuppression],
            ['instance', $instance->id, null],
            ['tenant', null, null],
            ['global', null, null],
        ] as [$scope, $targetInstance, $policy]) {
            $this->change($scope, GovernorMode::Off, $scope === 'global' ? null : $organization->id, $targetInstance, $policy);
            $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id)
                ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
            $allowed = $this->send($conversation, 'Repeated', $dispatch);
            $this->assertSame('sent', $allowed->fresh()->status);
            $this->change($scope, GovernorMode::Enforce, $scope === 'global' ? null : $organization->id, $targetInstance, $policy);
        }

        $this->change('policy', GovernorMode::Off, null, null, GovernorPolicyId::DuplicateSuppression);
        $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
        $this->assertSame('sent', $this->send($conversation, 'Repeated', $dispatch)->fresh()->status);
        $this->change('policy', GovernorMode::Enforce, null, null, GovernorPolicyId::DuplicateSuppression);

        $this->assertSame('enforce', $resolver->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
    }

    public function test_long_lived_dispatch_observes_off_shadow_enforce_off_transitions(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Transitions');
        $dispatch = app(OutboundDispatchService::class);
        $this->enableDuplicate($organization, $instance);
        $this->assertSame('sent', $this->send($conversation, 'Same', $dispatch)->fresh()->status);
        $this->change('instance', GovernorMode::Off, $organization->id, $instance->id);

        $this->assertSame('sent', $this->send($conversation, 'Same', $dispatch)->fresh()->status);
        $this->change('instance', GovernorMode::Shadow, $organization->id, $instance->id);
        $shadow = $this->send($conversation, 'Same', $dispatch);
        $this->assertSame('sent', $shadow->fresh()->status);
        $this->assertSame('shadow_would_suppress', $shadow->fresh()->governor_reason_code);
        $this->change('instance', GovernorMode::Enforce, $organization->id, $instance->id);
        $this->assertSame('suppressed', $this->send($conversation, 'Same', $dispatch)->fresh()->status);
        $this->change('instance', GovernorMode::Off, $organization->id, $instance->id);
        $this->assertSame('sent', $this->send($conversation, 'Same', $dispatch)->fresh()->status);
        $this->assertCount(4, $this->provider->sent);
    }

    public function test_atomic_path_keeps_purposes_human_messages_and_message_claims_distinct(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Categories');
        $this->enableDuplicate($organization, $instance);
        $dispatch = app(OutboundDispatchService::class);
        $first = $this->send($conversation, 'Identical text', $dispatch);
        app(TenantContext::class)->run($organization, fn () => $dispatch->dispatch($first));
        $notification = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Identical text', OutboundMessageSource::Automation, OutboundMessagePurpose::Notification,
        );
        $transactional = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Identical text', OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional,
        );
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin']);
        $human = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Identical text');
        foreach ([$notification, $transactional, $human] as $message) {
            app(TenantContext::class)->run($organization, fn () => $dispatch->dispatch($message));
            $this->assertSame('sent', $message->fresh()->status);
        }
        $this->assertCount(4, $this->provider->sent);
        $this->assertSame(1, $first->fresh()->send_attempts);
    }

    public function test_deduplication_window_expires_without_permanent_reservation(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Window');
        $this->enableDuplicate($organization, $instance);
        $this->send($conversation, 'Same');
        $this->assertSame('suppressed', $this->send($conversation, 'Same')->fresh()->status);
        $this->travel(61)->seconds();
        $this->assertSame('sent', $this->send($conversation, 'Same')->fresh()->status);
        $this->assertCount(2, $this->provider->sent);
    }

    public function test_shadow_does_not_leave_a_reservation_for_later_enforce(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Shadow transition');
        $this->enableDuplicate($organization, $instance);
        $this->change('instance', GovernorMode::Shadow, $organization->id, $instance->id);
        $shadow = $this->send($conversation, 'Same');
        $this->assertSame('sent', $shadow->fresh()->status);
        $this->assertNotNull($shadow->fresh()->deduplication_fingerprint);
        $shadowDuplicate = $this->send($conversation, 'Same');
        $this->assertSame('sent', $shadowDuplicate->fresh()->status);
        $this->assertSame('shadow_would_suppress', $shadowDuplicate->fresh()->governor_reason_code);
        $this->assertNotNull($shadowDuplicate->fresh()->deduplication_fingerprint);

        $this->change('instance', GovernorMode::Enforce, $organization->id, $instance->id);
        $enforced = $this->send($conversation, 'Same');
        $this->assertSame('sent', $enforced->fresh()->status);
        $this->assertNotNull($enforced->fresh()->deduplication_fingerprint);
        $this->assertSame('suppressed', $this->send($conversation, 'Same')->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_uncertain_result_keeps_claim_and_blocks_equivalent_new_intent(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Uncertain');
        $this->enableDuplicate($organization, $instance);
        $this->provider->throwNext = true;
        $first = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Same uncertain', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($first));
            $this->fail('The simulated provider timeout should propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated unknown provider result.', $exception->getMessage());
        }
        $this->assertSame('sending', $first->fresh()->status);
        $this->assertTrue($first->fresh()->payload['delivery_uncertain']);
        $second = $this->send($conversation, 'Same uncertain');
        $this->assertSame('suppressed', $second->fresh()->status);
        $this->assertCount(0, $this->provider->sent);
    }

    public function test_policy_modes_are_independent_and_legacy_flags_only_reduce_authority(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Policies');
        $this->enableDuplicate($organization, $instance);
        $scope = app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id);
        $this->assertSame('enforce', $scope->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
        $this->assertSame('off', $scope->policyMode(GovernorPolicyId::HumanPrecedence)->value);
        $this->assertSame('off', $scope->policyMode(GovernorPolicyId::Cooldown)->value);

        $this->send($conversation, 'Repeated');
        $this->assertSame('suppressed', $this->send($conversation, 'Repeated')->fresh()->status);
        config(['message_governor.enabled' => false, 'message_governor.shadow_enabled' => true]);
        $this->assertSame('shadow', app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
        $shadow = $this->send($conversation, 'Repeated');
        $this->assertSame('sent', $shadow->fresh()->status);
        config(['message_governor.shadow_enabled' => false]);
        $this->assertSame('off', app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id)
            ->policyMode(GovernorPolicyId::DuplicateSuppression)->value);
    }

    public function test_invalid_missing_or_unavailable_configuration_cannot_enable_a_policy(): void
    {
        [$organization, $instance] = $this->fixture('Invalid');
        $this->enableDuplicate($organization, $instance);
        $organization->settings = ['message_governor' => ['mode' => 'not-a-mode', 'policies' => ['duplicate_suppression' => 'enforce']]];
        $organization->save();
        $resolver = app(GovernorScopeResolver::class);
        $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id)->mode->value);
        $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id + 999)->mode->value);
        DB::table('organizations')->where('id', $organization->id)->update(['settings' => '"invalid-root"']);
        $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id)->mode->value);
        Schema::drop('platform_settings');
        $this->assertSame('off', $resolver->resolveScope($organization->id, $instance->id)->mode->value);
    }

    public function test_human_reply_with_governor_off_still_uses_access_checks(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Human');
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin']);
        $message = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Human reply');
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($message));
        $this->assertSame('sent', $message->fresh()->status);
        $this->assertSame('governor_disabled', $message->fresh()->governor_reason_code);

        $instance->is_active = false;
        $instance->save();
        $blocked = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Blocked by provider state');
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($blocked));
            $this->fail('Inactive provider should reject the send.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Inactive WhatsApp instance.', $exception->getMessage());
        }
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_command_requires_platform_admin_and_audits_changes(): void
    {
        [$organization, $instance] = $this->fixture('Audit');
        $ordinary = User::factory()->create(['organization_id' => $organization->id, 'is_active' => true]);
        $this->artisan('governor:mode', [
            'scope' => 'tenant', 'mode' => 'enforce', '--organization' => $organization->id,
            '--actor' => $ordinary->id, '--reason' => 'not authorized',
        ])->assertFailed();
        $this->assertDatabaseCount('platform_audit_logs', 0);

        $this->artisan('governor:mode', [
            'scope' => 'tenant', 'mode' => 'shadow', '--organization' => $organization->id,
            '--actor' => $this->actor->id, '--reason' => 'isolated test',
        ])->assertSuccessful();
        $audit = PlatformAuditLog::query()->sole();
        $this->assertSame($this->actor->id, $audit->actor_id);
        $this->assertSame($organization->id, $audit->organization_id);
        $this->assertSame('tenant', $audit->metadata['scope']);
        $this->assertSame('shadow', $audit->metadata['mode']);
        $this->assertSame('shadow', $organization->fresh()->settings['message_governor']['mode']);
        $this->assertSame('off', app(GovernorScopeResolver::class)->resolveScope($organization->id, $instance->id)->mode->value);
    }

    public function test_anti_loop_shadow_observes_without_blocking_or_starting_pause(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop shadow');
        $this->enableAntiLoop($organization, $instance, GovernorMode::Shadow);
        $this->seedLoop($conversation);
        $candidate = $this->send($conversation, 'Shadow candidate')->fresh();

        $this->assertSame('sent', $candidate->status);
        $this->assertSame('shadow_would_suppress', $candidate->governor_reason_code);
        $this->assertTrue($candidate->payload['governor_anti_loop']['shadow']);
        $this->assertSame('alternating_sequence', $candidate->payload['governor_anti_loop']['context']['classification']);
        $this->assertCount(1, $this->provider->sent);
        $this->assertDatabaseMissing('conversation_messages', ['governor_reason_code' => 'anti_loop_detected']);
    }

    public function test_anti_loop_shadow_records_recent_reopen_without_blocking(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop reopen shadow');
        $this->enableAntiLoop($organization, $instance, GovernorMode::Shadow);
        $conversation->update(['metadata' => ['reopened_after_close_at' => now()->subSeconds(30)->toISOString()]]);
        $this->seedLoop($conversation);

        $candidate = $this->send($conversation, 'Candidate after reopen')->fresh();

        $this->assertSame('sent', $candidate->status);
        $this->assertSame('shadow_would_suppress', $candidate->governor_reason_code);
        $this->assertSame('recent_inbound_reopen', data_get($candidate->payload, 'governor_anti_loop.context.classification'));
        $this->assertCount(1, $this->provider->sent);
        $this->assertSame(0, $conversation->events()->where('event_type', 'conversation.anti_loop_paused')->count());
    }

    public function test_anti_loop_enforce_pauses_only_automation_and_expires_without_extending(): void
    {
        $this->travelTo(now()->setMicrosecond(873248));
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop enforce');
        $this->enableAntiLoop($organization, $instance, GovernorMode::Enforce);
        $this->seedLoop($conversation);

        $first = $this->send($conversation, 'Candidate')->fresh();
        $this->assertSame('suppressed', $first->status);
        $this->assertSame('anti_loop_detected', $first->governor_reason_code);
        $this->assertSame(0, $first->send_attempts);
        $this->assertCount(0, $this->provider->sent);
        $pause = $conversation->events()->where('event_type', 'conversation.anti_loop_paused')->sole();
        $this->assertSame($pause->created_at->copy()->addSeconds(900)->toISOString(), $first->payload['governor_anti_loop']['until']);
        $this->assertSame($first->id, $first->payload['governor_anti_loop']['anchor_id']);

        $this->travel(60)->seconds();
        $next = $this->send($conversation, 'Another automatic response')->fresh();
        $this->assertSame('anti_loop_paused', $next->governor_reason_code);
        $this->assertSame($first->id, $next->payload['governor_anti_loop']['anchor_id']);
        $this->assertSame($first->payload['governor_anti_loop']['until'], $next->payload['governor_anti_loop']['until']);

        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin']);
        $human = app(OutboundIntentService::class)->createHumanText($conversation, $user, 'Human response');
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($human));
        $this->assertSame('sent', $human->fresh()->status);

        $receipt = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Receipt', OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional,
            ['source' => 'payment_flow', 'event_type' => 'payment.confirmed'],
        );
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($receipt));
        $this->assertSame('sent', $receipt->fresh()->status);

        $this->travel(841)->seconds();
        $this->assertSame('sent', $this->send($conversation, 'After expiry')->fresh()->status);
        $this->assertCount(3, $this->provider->sent);
    }

    public function test_anti_loop_is_off_without_explicit_scope_and_does_not_leak_between_tenants(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop enabled');
        [$other, $otherInstance, $otherConversation] = $this->fixture('Anti-loop other');
        $this->enableAntiLoop($organization, $instance, GovernorMode::Enforce);
        $this->change('tenant', GovernorMode::Enforce, $other->id);
        $this->change('instance', GovernorMode::Enforce, $other->id, $otherInstance->id);
        $this->seedLoop($conversation);
        $this->seedLoop($otherConversation);

        $this->assertSame('suppressed', $this->send($conversation, 'Blocked')->fresh()->status);
        $this->assertSame('sent', $this->send($otherConversation, 'Other tenant')->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_anti_loop_human_history_breaks_alternation(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop human reset');
        $this->enableAntiLoop($organization, $instance, GovernorMode::Enforce);
        $this->seedLoop($conversation);
        $message = ConversationMessage::query()->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')->latest('id')->firstOrFail();
        $message->update(['outbound_source' => 'human', 'sender_type' => 'attendant']);

        $this->assertSame('sent', $this->send($conversation, 'Legitimate reply')->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    public function test_anti_loop_notifies_authorized_users_once_and_allows_audited_release(): void
    {
        [$organization, $instance, $conversation] = $this->fixture('Anti-loop alert');
        [$other] = $this->fixture('Outside organization');
        $authorized = User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin', 'is_active' => true]);
        $outsider = User::factory()->create(['organization_id' => $other->id, 'role' => 'admin', 'is_active' => true]);
        $this->enableAntiLoop($organization, $instance, GovernorMode::Enforce);
        $this->seedLoop($conversation);
        $this->send($conversation, 'First blocked');
        $this->send($conversation, 'Second blocked');

        $this->assertSame(1, $authorized->notifications()->count());
        $this->assertSame(0, $outsider->notifications()->count());
        $this->assertSame(1, $conversation->events()->where('event_type', 'conversation.anti_loop_paused')->count());
        $options = [
            '--organization' => $organization->id,
            '--instance' => $instance->id,
            '--conversation' => $conversation->id,
            '--reason' => 'Reviewed synthetic loop',
        ];
        $this->artisan('governor:anti-loop-release', $options + ['--actor' => $authorized->id])->assertFailed();
        $this->artisan('governor:anti-loop-release', $options + ['--actor' => $this->actor->id])->assertSuccessful();
        $this->assertSame(1, $conversation->events()->where('event_type', 'conversation.anti_loop_released')->count());
        $this->travel(2)->seconds();
        $this->assertSame('sent', $this->send($conversation, 'After manual release')->fresh()->status);
        $this->assertCount(1, $this->provider->sent);
    }

    private function enableAntiLoop(Organization $organization, WhatsappInstance $instance, GovernorMode $mode): void
    {
        config(['message_governor.anti_loop.mode' => $mode->value]);
        $this->change('global', GovernorMode::Enforce);
        $this->change('policy', $mode, null, null, GovernorPolicyId::AntiLoop);
        $this->change('tenant', GovernorMode::Enforce, $organization->id);
        $this->change('policy', $mode, $organization->id, null, GovernorPolicyId::AntiLoop);
        $this->change('instance', GovernorMode::Enforce, $organization->id, $instance->id);
        $this->change('policy', $mode, $organization->id, $instance->id, GovernorPolicyId::AntiLoop);
    }

    private function seedLoop(Conversation $conversation): void
    {
        for ($i = 0; $i < 7; $i++) {
            $inbound = $i % 2 === 0;
            $at = now()->subSeconds(14 - $i);
            ConversationMessage::create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'external_message_id' => 'anti-loop-'.$conversation->id.'-'.$i,
                'direction' => $inbound ? 'inbound' : 'outbound',
                'sender_type' => $inbound ? 'contact' : 'system',
                'outbound_source' => $inbound ? null : 'automation',
                'outbound_purpose' => $inbound ? null : 'conversation',
                'contact_phone' => $conversation->contact->phone,
                'message_type' => 'text',
                'body' => 'Synthetic '.$i,
                'status' => $inbound ? 'received' : 'sent',
                'received_at' => $inbound ? $at : null,
                'sent_at' => $inbound ? null : $at,
                'payload' => [],
            ]);
        }
    }

    private function enableDuplicate(Organization $organization, WhatsappInstance $instance): void
    {
        $this->change('global', GovernorMode::Enforce);
        $this->change('tenant', GovernorMode::Enforce, $organization->id);
        $this->change('policy', GovernorMode::Enforce, $organization->id, null, GovernorPolicyId::DuplicateSuppression);
        $this->change('instance', GovernorMode::Enforce, $organization->id, $instance->id);
        $this->change('policy', GovernorMode::Enforce, $organization->id, $instance->id, GovernorPolicyId::DuplicateSuppression);
    }

    private function change(
        string $scope,
        GovernorMode $mode,
        ?int $organizationId = null,
        ?int $instanceId = null,
        ?GovernorPolicyId $policy = null,
    ): void {
        app(GovernorConfigurationWriter::class)->change(
            $this->actor, $scope, $mode, 'isolated test', $organizationId, $instanceId, $policy,
        );
    }

    private function send(Conversation $conversation, string $body, ?OutboundDispatchService $dispatch = null)
    {
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, $body, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        app(TenantContext::class)->run(
            $conversation->organization_id,
            fn () => ($dispatch ?? app(OutboundDispatchService::class))->dispatch($message),
        );

        return $message;
    }

    private function sendThroughEvent(Organization $organization, Conversation $conversation, string $body)
    {
        $message = app(OutboundIntentService::class)->createSystemText(
            $conversation, $body, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
        );
        $event = app(DomainEventBus::class)->record(
            $organization->id, $conversation->id, 'message.send_requested',
            ['message_id' => $message->id], 'scoped-test:'.$message->id,
        );
        // Dispatch-created events must be consumed first: the event engine
        // intentionally blocks later effects in the same conversation.
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $next = DomainEvent::query()
                ->where('organization_id', $organization->id)
                ->where('conversation_id', $conversation->id)
                ->where('id', '<=', $event->id)
                ->where('status', 'pending')
                ->orderBy('id')
                ->first();
            if (! $next) {
                break;
            }
            (new ProcessDomainEvent($next->id, $organization->id))->handle();
        }
        $this->assertSame('completed', $event->fresh()->status);

        return $message;
    }

    private function fixture(string $name): array
    {
        $organization = Organization::create([
            'name' => $name, 'is_active' => true, 'plan' => 'pro',
            'settings' => ['automation_engine' => 'external'],
        ]);
        $department = Department::create([
            'organization_id' => $organization->id, 'name' => 'Service',
            'slug' => 'service-'.$organization->id, 'is_default' => true, 'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id, 'name' => 'Main',
            'provider' => 'evolution_go', 'instance_key' => 'scoped-'.$organization->id,
            'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only',
            'status' => 'connected', 'is_active' => true,
        ]);
        $contact = Contact::create([
            'organization_id' => $organization->id, 'name' => 'Customer',
            'phone' => '551199990'.str_pad((string) $organization->id, 4, '0', STR_PAD_LEFT),
            'is_active' => true,
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'origin' => 'whatsapp', 'status' => 'waiting', 'opened_at' => now(),
        ]);

        return [$organization, $instance, $conversation];
    }
}

final class ScopedRecordingProvider implements MessagingProvider
{
    /** @var list<OutboundMessageDTO> */
    public array $sent = [];

    public bool $throwNext = false;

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
        if ($this->throwNext) {
            $this->throwNext = false;
            throw new RuntimeException('Simulated unknown provider result.');
        }
        $this->sent[] = $message;

        return new ProviderMessageResult(ok: true, status: 200, providerMessageId: 'scoped-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
