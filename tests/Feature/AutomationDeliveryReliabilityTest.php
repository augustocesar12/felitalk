<?php

namespace Tests\Feature;

use App\Jobs\DeliverDomainEvent;
use App\Models\AutomationWebhook;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\Organization;
use App\Services\Messaging\EventCatalog;
use App\Services\Messaging\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AutomationDeliveryReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.webhook_hosts' => ['n8n.test'], 'event_engine.delivery_max_attempts' => 3]);
    }

    public function test_versioned_envelope_hmac_and_safe_payload_are_delivered(): void
    {
        [$event, $delivery] = $this->fixture(['safe' => 'ok', 'message_data' => ['raw' => 'secret'], 'correlation_id' => 'corr-1']);
        Http::fake(['*' => Http::response([], 204)]);
        (new DeliverDomainEvent($delivery->id))->handle();
        $this->assertSame('delivered', $delivery->fresh()->status);
        Http::assertSent(function ($request) use ($event) {
            $body = json_decode($request->body(), true);

            return $body['id'] === $event->event_id && $body['event'] === 'message.received'
                && $body['version'] === 1 && $body['tenant_id'] === (string) $event->organization_id
                && $body['correlation_id'] === 'corr-1' && ! isset($body['data']['message_data'])
                && $request->header('X-FeliTalk-Signature-Version')[0] === 'v1'
                && app(WebhookSignature::class)->verify($request->body(), str_repeat('s', 32), $request->header('X-FeliTalk-Timestamp')[0], $request->header('X-FeliTalk-Signature')[0]);
        });
    }

    #[DataProvider('deliveryStatusProvider')]
    public function test_permanent_4xx_fails_immediately_but_408_429_and_5xx_retry(int $http, string $expected): void
    {
        [, $delivery] = $this->fixture([], 'event-'.$http);
        Http::fake(['*' => Http::response([], $http)]);
        (new DeliverDomainEvent($delivery->id))->handle();
        $delivery->refresh();
        $this->assertSame($expected, $delivery->status, 'HTTP '.$http);
        $this->assertCount(1, $delivery->attempt_log);
        $this->assertSame($http, $delivery->attempt_log[0]['http_status']);
        $this->assertSame($expected === 'pending', $delivery->available_at !== null);
    }

    public static function deliveryStatusProvider(): array
    {
        return [[400, 'failed'], [408, 'pending'], [429, 'pending'], [500, 'pending']];
    }

    public function test_retry_exhaustion_moves_delivery_to_dlq_state_and_idempotency_prevents_duplicates(): void
    {
        [$event, $delivery, $hook] = $this->fixture();
        EventDelivery::firstOrCreate(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id]);
        $this->assertDatabaseCount('event_deliveries', 1);
        $delivery->update(['attempts' => 2]);
        Http::fake(['*' => Http::response([], 503)]);
        (new DeliverDomainEvent($delivery->id))->handle();
        $this->assertSame('failed', $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->resolved_at);
        $this->assertNull($delivery->fresh()->available_at);
    }

    public function test_signature_replay_window_rejects_old_or_tampered_requests(): void
    {
        $signer = app(WebhookSignature::class);
        $timestamp = (string) time();
        $signature = $signer->sign('{"ok":true}', 'secret', $timestamp);
        $this->assertTrue($signer->verify('{"ok":true}', 'secret', $timestamp, $signature));
        $this->assertFalse($signer->verify('{"ok":false}', 'secret', $timestamp, $signature));
        $this->assertFalse($signer->verify('{"ok":true}', 'secret', $timestamp, $signature, time() + 301));
    }

    public function test_catalog_contains_initial_commercial_contract(): void
    {
        foreach (['conversation.created', 'conversation.assigned', 'contact.updated', 'opportunity.won', 'sla.breached', 'automation.triggered'] as $event) {
            $this->assertContains($event, EventCatalog::EVENTS);
        }
    }

    private function fixture(array $payload = [], ?string $key = null): array
    {
        $organization = Organization::query()->create(['name' => 'Tenant '.uniqid(), 'plan' => Organization::PLAN_PRO, 'is_active' => true]);
        $hook = AutomationWebhook::query()->create([
            'organization_id' => $organization->id, 'name' => 'n8n', 'event_name' => '*',
            'webhook_url' => 'https://n8n.test/hook', 'secret' => str_repeat('s', 32), 'is_active' => true,
            'environment' => 'production', 'release_status' => 'production',
        ]);
        $event = DomainEvent::query()->create([
            'event_id' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'type' => 'message.received', 'deduplication_key' => $key ?: (string) Str::uuid(),
            'payload' => $payload, 'status' => 'completed',
        ]);
        $delivery = EventDelivery::query()->create(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id]);

        return [$event, $delivery, $hook];
    }
}
