<?php

namespace Tests\Feature;

use App\Jobs\DeliverDomainEvent;
use App\Jobs\ProcessDomainEvent;
use App\Models\AutomationWebhook;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AutomationWebhookMatchingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.webhook_hosts' => ['n8n.test']]);
        Queue::fake();
    }

    public function test_message_received_creates_and_dispatches_delivery_for_active_homologation_receiver(): void
    {
        $organization = $this->organization();
        $hook = $this->hook($organization);
        $event = $this->event($organization);

        (new ProcessDomainEvent($event->id, $organization->id))->handle();

        $delivery = EventDelivery::sole();
        $this->assertSame($hook->id, $delivery->automation_webhook_id);
        $this->assertSame('pending', $delivery->status);
        $this->assertSame('completed', $event->fresh()->status);
        Queue::assertPushed(DeliverDomainEvent::class, fn (DeliverDomainEvent $job) => $job->deliveryId === $delivery->id
            && $job->organizationId === $organization->id);
    }

    public function test_inactive_receiver_does_not_create_delivery(): void
    {
        $organization = $this->organization();
        $this->hook($organization, ['is_active' => false]);

        (new ProcessDomainEvent($this->event($organization)->id, $organization->id))->handle();

        $this->assertDatabaseCount('event_deliveries', 0);
    }

    public function test_different_event_does_not_create_delivery(): void
    {
        $organization = $this->organization();
        $this->hook($organization, ['event_name' => 'message.sent']);

        (new ProcessDomainEvent($this->event($organization)->id, $organization->id))->handle();

        $this->assertDatabaseCount('event_deliveries', 0);
    }

    public function test_receiver_from_another_tenant_does_not_create_delivery(): void
    {
        $organization = $this->organization();
        $this->hook($this->organization());

        (new ProcessDomainEvent($this->event($organization)->id, $organization->id))->handle();

        $this->assertDatabaseCount('event_deliveries', 0);
    }

    public function test_draft_receiver_does_not_create_delivery(): void
    {
        $organization = $this->organization();
        $this->hook($organization, ['release_status' => 'draft']);

        (new ProcessDomainEvent($this->event($organization)->id, $organization->id))->handle();

        $this->assertDatabaseCount('event_deliveries', 0);
    }

    public function test_duplicate_processing_does_not_duplicate_delivery(): void
    {
        $organization = $this->organization();
        $this->hook($organization);
        $event = $this->event($organization);

        (new ProcessDomainEvent($event->id, $organization->id))->handle();
        $event->update(['status' => 'pending']);
        (new ProcessDomainEvent($event->id, $organization->id))->handle();

        $this->assertDatabaseCount('event_deliveries', 1);
    }

    public function test_homologation_delivery_is_sent_and_feature_denial_is_explicit(): void
    {
        $organization = $this->organization();
        $hook = $this->hook($organization);
        $event = $this->event($organization, ['status' => 'completed']);
        $delivery = EventDelivery::create(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id]);
        Http::fake(['*' => Http::response([], 200)]);

        (new DeliverDomainEvent($delivery->id, $organization->id))->handle();

        $this->assertSame('delivered', $delivery->fresh()->status);
        Http::assertSentCount(1);

        $organizationWithoutFeature = $this->organization(['plan' => Organization::PLAN_ESSENTIAL]);
        $blockedHook = $this->hook($organizationWithoutFeature);
        $blockedEvent = $this->event($organizationWithoutFeature, ['status' => 'completed']);
        $blockedDelivery = EventDelivery::create([
            'domain_event_id' => $blockedEvent->id,
            'automation_webhook_id' => $blockedHook->id,
        ]);

        (new DeliverDomainEvent($blockedDelivery->id, $organizationWithoutFeature->id))->handle();

        $this->assertSame('cancelled', $blockedDelivery->fresh()->status);
        Http::assertSentCount(1);
    }

    private function organization(array $overrides = []): Organization
    {
        return Organization::create(array_merge([
            'name' => 'Tenant '.Str::uuid(),
            'plan' => Organization::PLAN_PRO,
            'is_active' => true,
        ], $overrides));
    }

    private function hook(Organization $organization, array $overrides = []): AutomationWebhook
    {
        return AutomationWebhook::create(array_merge([
            'organization_id' => $organization->id,
            'name' => 'n8n homologation',
            'event_name' => 'message.received',
            'environment' => 'testing',
            'release_status' => 'homologation',
            'webhook_url' => 'https://n8n.test/webhook/message-received',
            'secret' => str_repeat('s', 32),
            'is_active' => true,
        ], $overrides));
    }

    private function event(Organization $organization, array $overrides = []): DomainEvent
    {
        return DomainEvent::create(array_merge([
            'event_id' => (string) Str::uuid(),
            'organization_id' => $organization->id,
            'conversation_id' => null,
            'type' => 'message.received',
            'deduplication_key' => $organization->id.':'.Str::uuid(),
            'payload' => [],
            'status' => 'pending',
        ], $overrides));
    }
}
