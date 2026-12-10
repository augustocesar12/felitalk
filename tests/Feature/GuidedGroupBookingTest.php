<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuidedGroupBookingTest extends TestCase
{
    use RefreshDatabase;

    public function test_assisted_group_offer_requires_consent_and_retries_with_same_operation(): void
    {
        [$conversation, $user] = $this->conversation();
        $this->link($conversation, '501');
        $organization = $conversation->organization;
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_booking_enabled' => true],
        ])]);
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        $conversation->update(['requires_human' => true, 'metadata' => ['guided_scheduling' => [
            'version' => 7,
            'stage' => 'group_intake',
            'group' => ['status' => 'awaiting_human', 'requests' => [
                ['id' => '42-1', 'beneficiary' => ['type' => 'self', 'label' => 'você'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']], 'identity' => ['status' => 'operator_verified', 'customer_id' => '501']],
                ['id' => '42-2', 'beneficiary' => ['type' => 'third_party', 'label' => 'seu pai'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']], 'identity' => ['status' => 'operator_verified', 'customer_id' => '502']],
            ]],
        ]]]);
        $attempts = [];
        $reconciliations = 0;
        Http::fake(function ($request) use ($date, &$attempts, &$reconciliations) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/professionals')) {
                return Http::response(['data' => [['id' => '20', 'name' => 'Profissional']]]);
            }
            if (str_ends_with($path, '/availability')) {
                return Http::response(['data' => [
                    ['starts_at' => $date.'T09:00:00-03:00'], ['starts_at' => $date.'T09:30:00-03:00'],
                ], 'quote' => ['duration_minutes' => 30, 'price' => '50.00']]);
            }
            if (str_contains($path, '/appointment-groups/group:') || str_contains($path, '/appointment-groups/group%3A')) {
                $reconciliations++;

                return Http::response(['data' => [], 'meta' => ['state' => 'not_found']]);
            }
            if (str_ends_with($path, '/appointment-groups')) {
                $attempts[] = ['key' => $request->header('Idempotency-Key'), 'payload' => $request->data()];
                if (count($attempts) === 1) {
                    return Http::response([], 503);
                }

                return Http::response(['data' => [
                    ['id' => '900', 'customer_id' => '501', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:00:00-03:00', 'status' => 'confirmado'],
                    ['id' => '901', 'customer_id' => '502', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:30:00-03:00', 'status' => 'confirmado'],
                ]], 201);
            }

            return Http::response([], 404);
        });
        $plan = route('conversations.scheduling.group-booking.plan', $conversation);
        $confirm = route('conversations.scheduling.group-booking.confirm', $conversation);
        $response = $this->actingAs($user)->postJson($plan, ['expected_version' => 7, 'relationship' => 'consecutive'])
            ->assertOk()->assertJsonPath('data.version', 8)->assertJsonCount(1, 'data.planning.offers');
        $offer = $response->json('data.planning.offers.0.id');
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 8, 'offer_id' => $offer, 'customer_confirmed' => false])->assertUnprocessable();
        $this->assertCount(0, $attempts);
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 8, 'offer_id' => $offer, 'customer_confirmed' => true])->assertConflict();
        $this->assertSame('booking_pending', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($plan, ['expected_version' => 9, 'relationship' => 'consecutive'])->assertConflict();
        $this->actingAs($user)->postJson(route('conversations.scheduling.group-booking.reconcile', $conversation), ['expected_version' => 9])
            ->assertOk()->assertJsonPath('data.remote_state', 'not_found');
        $this->assertSame(1, $reconciliations);
        $this->assertCount(1, $attempts);
        $this->assertSame('booking_pending', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 9, 'offer_id' => $offer, 'customer_confirmed' => true])->assertOk()->assertJsonPath('data.1.id', '901');
        $this->assertCount(2, $attempts);
        $this->assertSame($attempts[0], $attempts[1]);
        $this->assertSame('confirmed', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 9, 'offer_id' => $offer, 'customer_confirmed' => true])->assertOk();
        $this->assertCount(2, $attempts);
    }

    public function test_named_requester_beneficiary_preserves_name_in_immutable_group_attempt(): void
    {
        [$conversation, $user] = $this->conversation();
        $this->link($conversation, '501');
        $organization = $conversation->organization;
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_booking_enabled' => true, 'group_requester_beneficiaries_enabled' => true],
        ])]);
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        $conversation->update(['requires_human' => true, 'metadata' => ['guided_scheduling' => [
            'version' => 7,
            'stage' => 'group_intake',
            'group' => ['status' => 'awaiting_human', 'requests' => [
                ['id' => '42-1', 'beneficiary' => ['type' => 'self', 'label' => 'você'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']], 'identity' => ['status' => 'operator_verified', 'customer_id' => '501']],
                ['id' => '42-2', 'beneficiary' => ['type' => 'third_party', 'label' => 'seu pai', 'declared_name' => 'Mario Silva'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']], 'identity' => ['status' => 'operator_verified', 'customer_id' => '501', 'mode' => 'requester_beneficiary']],
            ]],
        ]]]);
        $attempts = [];
        $reconciliations = 0;
        Http::fake(function ($request) use ($date, &$attempts, &$reconciliations) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if (str_ends_with($path, '/professionals')) {
                return Http::response(['data' => [['id' => '20', 'name' => 'Profissional']]]);
            }
            if (str_ends_with($path, '/availability')) {
                return Http::response(['data' => [
                    ['starts_at' => $date.'T09:00:00-03:00'], ['starts_at' => $date.'T09:30:00-03:00'],
                ], 'quote' => ['duration_minutes' => 30, 'price' => '50.00']]);
            }
            if (str_contains($path, '/appointment-groups/group:') || str_contains($path, '/appointment-groups/group%3A')) {
                $reconciliations++;

                return Http::response(['data' => [], 'meta' => ['state' => 'not_found']]);
            }
            if (str_ends_with($path, '/appointment-groups')) {
                $attempts[] = ['key' => $request->header('Idempotency-Key'), 'payload' => $request->data()];
                if (count($attempts) === 1) {
                    return Http::response([], 503);
                }

                return Http::response(['data' => [
                    ['id' => '900', 'customer_id' => '501', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:00:00-03:00', 'status' => 'confirmado'],
                    ['id' => '901', 'customer_id' => '501', 'beneficiary_name' => 'Mario Silva', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:30:00-03:00', 'status' => 'confirmado'],
                ]], 201);
            }

            return Http::response([], 404);
        });
        $plan = route('conversations.scheduling.group-booking.plan', $conversation);
        $confirm = route('conversations.scheduling.group-booking.confirm', $conversation);
        $response = $this->actingAs($user)->postJson($plan, ['expected_version' => 7, 'relationship' => 'consecutive'])
            ->assertOk()->assertJsonPath('data.version', 8)->assertJsonCount(1, 'data.planning.offers');
        $offer = $response->json('data.planning.offers.0.id');
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 8, 'offer_id' => $offer, 'customer_confirmed' => false])->assertUnprocessable();
        $this->assertCount(0, $attempts);
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 8, 'offer_id' => $offer, 'customer_confirmed' => true])->assertConflict();
        $this->assertSame('booking_pending', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($plan, ['expected_version' => 9, 'relationship' => 'consecutive'])->assertConflict();
        $this->actingAs($user)->postJson(route('conversations.scheduling.group-booking.reconcile', $conversation), ['expected_version' => 9])
            ->assertOk()->assertJsonPath('data.remote_state', 'not_found');
        $this->assertSame(1, $reconciliations);
        $this->assertCount(1, $attempts);
        $this->assertSame('booking_pending', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 9, 'offer_id' => $offer, 'customer_confirmed' => true])->assertOk()->assertJsonPath('data.1.id', '901');
        $this->assertCount(2, $attempts);
        $this->assertSame($attempts[0], $attempts[1]);
        $this->assertSame('Mario Silva', data_get($attempts[0], 'payload.items.1.beneficiary_name'));
        $this->assertSame(501, data_get($attempts[0], 'payload.items.1.customer_id'));
        $this->assertSame('confirmed', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->actingAs($user)->postJson($confirm, ['expected_version' => 9, 'offer_id' => $offer, 'customer_confirmed' => true])->assertOk();
        $this->assertCount(2, $attempts);
    }

    private function conversation(bool $enabled = true): array
    {
        $organization = Organization::create([
            'name' => 'Empresa '.Str::random(5), 'timezone' => 'America/Sao_Paulo', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => $enabled]],
        ]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'atendimento-'.Str::lower(Str::random(5)), 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'WhatsApp', 'provider' => 'evolution_go',
            'instance_key' => 'main-'.Str::random(5), 'base_url' => 'https://evolution.example.test', 'api_key' => 'secret', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Cliente', 'phone' => '5511999999999', 'email' => 'cliente@example.test', 'contact_type' => 'prospect']);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id, 'status' => 'waiting', 'priority' => 'normal', 'origin' => 'whatsapp']);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');

        return [$conversation, $user];
    }

    private function link(Conversation $conversation, string $externalId): void
    {
        ExternalReference::create(['organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
            'external_id' => $externalId, 'metadata' => ['name' => 'Cliente ERPRO']]);
    }
}
