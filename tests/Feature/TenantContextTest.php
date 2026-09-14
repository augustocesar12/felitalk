<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainEvent;
use App\Models\Conversation;
use App\Models\CrmOpportunity;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\User;
use App\Services\Messaging\DomainEventBus;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_middleware_exposes_context_during_request_and_clears_it_afterwards(): void
    {
        $organization = $this->organization('Empresa A');
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->app['router']->get('/_test/tenant-context', function (TenantContext $context) {
            return response()->json([
                'organization_id' => $context->id(),
                'attribute_id' => request()->attributes->get('tenant')?->id,
            ]);
        })->middleware(['web', 'auth', 'tenant']);

        $this->actingAs($user)->getJson('/_test/tenant-context')
            ->assertOk()
            ->assertExactJson([
                'organization_id' => $organization->id,
                'attribute_id' => $organization->id,
            ]);

        $this->assertFalse(app(TenantContext::class)->hasTenant());
    }

    public function test_active_context_rejects_cross_tenant_domain_event(): void
    {
        Queue::fake();
        $organization = $this->organization('Empresa A');
        $otherOrganization = $this->organization('Empresa B');
        $context = app(TenantContext::class);

        $this->expectException(LogicException::class);

        $context->run($organization, fn () => app(DomainEventBus::class)->record(
            $otherOrganization->id,
            null,
            'test.cross_tenant',
            [],
            'cross-tenant',
        ));
    }

    public function test_domain_event_job_carries_the_tenant_id(): void
    {
        Queue::fake();
        $organization = $this->organization('Empresa A');

        app(TenantContext::class)->run($organization, fn () => app(DomainEventBus::class)->record(
            $organization->id,
            null,
            'test.tenant_payload',
            [],
            'tenant-payload',
        ));

        Queue::assertPushed(ProcessDomainEvent::class, fn (ProcessDomainEvent $job) => $job->organizationId === $organization->id
        );
    }

    public function test_domain_event_rejects_a_conversation_from_another_tenant(): void
    {
        Queue::fake();
        $organization = $this->organization('Empresa A');
        $otherOrganization = $this->organization('Empresa B');
        $department = Department::query()->create([
            'organization_id' => $otherOrganization->id,
            'name' => 'Atendimento B',
            'slug' => 'event-conversation-b',
            'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $otherOrganization->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        try {
            app(DomainEventBus::class)->record(
                $organization->id,
                $conversation->id,
                'test.cross_tenant_conversation',
                [],
                'cross-tenant-conversation',
            );
            $this->fail('A cross-tenant conversation must not be accepted.');
        } catch (LogicException) {
            $this->assertDatabaseCount('domain_events', 0);
            Queue::assertNothingPushed();
        }
    }

    public function test_integration_request_uses_credential_tenant_and_clears_context(): void
    {
        $organization = $this->organization('Empresa A');
        $integration = IntegrationApplication::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Test integration',
            'client_id' => 'tenant-context-client',
            'secret_hash' => hash('sha256', 'test-secret'),
            'allowed_origins' => [],
            'permissions' => ['read'],
            'is_active' => true,
        ]);

        $this->app['router']->get('/_test/integration-tenant-context', function (TenantContext $context) {
            return response()->json([
                'organization_id' => $context->id(),
                'attribute_id' => request()->attributes->get('tenant')?->id,
            ]);
        })->middleware(['api', 'integration']);

        $this->getJson('/_test/integration-tenant-context', [
            'X-Client-Id' => $integration->client_id,
            'Authorization' => 'Bearer test-secret',
        ])->assertOk()->assertExactJson([
            'organization_id' => $organization->id,
            'attribute_id' => $organization->id,
        ]);

        $this->assertFalse(app(TenantContext::class)->hasTenant());
    }

    public function test_job_payload_cannot_be_used_to_process_an_event_from_another_tenant(): void
    {
        $organization = $this->organization('Empresa A');
        $otherOrganization = $this->organization('Empresa B');
        $event = DomainEvent::query()->create([
            'event_id' => 'event-cross-tenant',
            'organization_id' => $otherOrganization->id,
            'type' => 'test',
            'payload' => [],
            'deduplication_key' => 'cross-tenant-job',
            'status' => 'pending',
        ]);

        (new ProcessDomainEvent($event->id, $organization->id))->handle();

        $this->assertSame('pending', $event->fresh()->status);
        $this->assertFalse(app(TenantContext::class)->hasTenant());
    }

    public function test_critical_route_bound_resources_cannot_cross_tenants(): void
    {
        $organization = $this->organization('Empresa A');
        $otherOrganization = $this->organization('Empresa B');
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $department = Department::query()->create([
            'organization_id' => $otherOrganization->id,
            'name' => 'Atendimento B',
            'slug' => 'atendimento-b',
            'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $otherOrganization->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);
        $opportunity = CrmOpportunity::query()->create([
            'organization_id' => $otherOrganization->id,
            'title' => 'Oportunidade B',
            'stage' => 'new',
            'probability' => 10,
        ]);

        $this->actingAs($user)
            ->getJson(route('conversations.messages.latest', $conversation))
            ->assertForbidden();
        $this->actingAs($user)
            ->patch(route('crm.opportunities.stage', $opportunity), ['stage' => 'won'])
            ->assertForbidden();

        $this->assertSame('new', $opportunity->fresh()->stage);
    }

    private function organization(string $name): Organization
    {
        return Organization::query()->create([
            'name' => $name,
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
            'plan' => 'pro',
        ]);
    }
}
