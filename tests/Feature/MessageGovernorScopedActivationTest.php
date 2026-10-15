<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\GovernorConfigurationWriter;
use App\Services\Messaging\GovernorMode;
use App\Services\Messaging\GovernorPolicyId;
use App\Services\Messaging\GovernorScopeResolver;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessagePurpose;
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

    public function key(): string { return 'evolution_go'; }

    public function parseInbound(array $payload): InboundMessageDTO { throw new RuntimeException('Not used.'); }

    public function shouldProcessInbound(InboundMessageDTO $message): bool { return true; }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        if ($this->throwNext) {
            $this->throwNext = false;
            throw new RuntimeException('Simulated unknown provider result.');
        }
        $this->sent[] = $message;

        return new ProviderMessageResult(ok: true, status: 200, providerMessageId: 'scoped-'.count($this->sent));
    }

    public function download(MediaReference $media): ?string { return null; }
}
