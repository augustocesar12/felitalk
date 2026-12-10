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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConversationSchedulingIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_links_group_beneficiary_without_replacing_requester_contact(): void
    {
        [$conversation, $user] = $this->conversation();
        $organization = $conversation->organization;
        $organization->update(['settings' => array_merge($organization->settings ?? [], [
            'services_automation' => ['group_beneficiary_names_enabled' => true],
        ])]);
        $this->link($conversation, '501');
        $conversation->update(['requires_human' => true, 'metadata' => ['guided_scheduling' => [
            'version' => 7,
            'stage' => 'group_intake',
            'group' => ['status' => 'awaiting_human', 'requests' => [
                ['id' => '42-1', 'beneficiary' => ['type' => 'self']],
                ['id' => '42-2', 'beneficiary' => ['type' => 'third_party', 'declared_name' => 'Carlos Silva']],
            ]],
        ]]]);
        Http::fake([
            '*/customers/501' => Http::response(['data' => ['id' => '501', 'name' => 'Solicitante']]),
            '*/customers/502' => Http::response(['data' => ['id' => '502', 'name' => 'Carlos Silva']]),
        ]);
        $endpoint = route('conversations.scheduling.group-beneficiaries.store', [$conversation, 'beneficiary' => '42-2']);
        $this->actingAs($user)->postJson($endpoint, [
            'customer_id' => 501, 'expected_version' => 7, 'identity_confirmed' => true,
        ])->assertConflict();
        $this->actingAs($user)->postJson($endpoint, [
            'customer_id' => 502, 'expected_version' => 7, 'identity_confirmed' => true,
        ])->assertOk()->assertJsonPath('data.request.identity.customer_id', '502')->assertJsonPath('data.version', 8);
        $this->actingAs($user)->postJson($endpoint, [
            'customer_id' => 502, 'expected_version' => 7, 'identity_confirmed' => true,
        ])->assertConflict();
        $this->assertDatabaseHas('external_references', ['entity_type' => Contact::class, 'entity_id' => $conversation->contact_id, 'external_id' => '501']);
        $this->assertDatabaseMissing('external_references', ['entity_type' => Contact::class, 'entity_id' => $conversation->contact_id, 'external_id' => '502']);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_operator_can_use_requester_for_named_beneficiary_only_with_opt_in(): void
    {
        [$conversation, $user] = $this->conversation();
        $organization = $conversation->organization;
        $settings = $organization->settings ?? [];
        data_set($settings, 'services_automation.group_beneficiary_names_enabled', true);
        $organization->update(['settings' => $settings]);
        $this->link($conversation, '501');
        $conversation->update(['requires_human' => true, 'metadata' => ['guided_scheduling' => [
            'version' => 7, 'stage' => 'group_intake',
            'group' => ['status' => 'awaiting_human', 'requests' => [
                ['id' => '42-1', 'beneficiary' => ['type' => 'self'], 'identity' => ['status' => 'operator_verified', 'customer_id' => '501']],
                ['id' => '42-2', 'beneficiary' => ['type' => 'third_party', 'declared_name' => 'Mario Silva']],
            ]],
        ]]]);
        Http::fake(['*/customers/501' => Http::response(['data' => ['id' => '501', 'name' => 'Solicitante']])]);
        $endpoint = route('conversations.scheduling.group-beneficiaries.store', [$conversation, 'beneficiary' => '42-2']);
        $payload = ['link_mode' => 'requester_beneficiary', 'expected_version' => 7, 'identity_confirmed' => true];
        $this->actingAs($user)->postJson($endpoint, $payload)->assertForbidden();
        data_set($settings, 'services_automation.group_requester_beneficiaries_enabled', true);
        $organization->update(['settings' => $settings]);
        $this->actingAs($user)->postJson($endpoint, $payload + ['customer_id' => 502])->assertConflict();
        $this->actingAs($user)->postJson($endpoint, $payload)->assertOk()
            ->assertJsonPath('data.request.identity.customer_id', '501')
            ->assertJsonPath('data.request.identity.mode', 'requester_beneficiary');
        $this->assertSame(1, ExternalReference::query()->where('entity_type', Contact::class)->where('entity_id', $conversation->contact_id)->count());
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_ui_and_backend_are_blocked_without_entitlement(): void
    {
        [$conversation, $user] = $this->conversation(false);
        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()->assertDontSee('Agenda Integrada')->assertDontSee('>Agendar<', false);
        $this->actingAs($user)->getJson(route('conversations.scheduling.state', $conversation))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_customer_link_happy_path_appointment_and_timeline(): void
    {
        [$conversation, $user] = $this->conversation();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/customers/search') => Http::response(['data' => [[
                    'id' => '501', 'name' => 'Cliente ERPRO', 'phone' => '5511999999999', 'email' => 'cliente@example.test',
                ]]]),
                str_ends_with($path, '/customers/501') => Http::response(['data' => [
                    'id' => '501', 'name' => 'Cliente ERPRO', 'phone' => '5511999999999', 'email' => 'cliente@example.test',
                ]]),
                str_ends_with($path, '/appointments/900') && $request->method() === 'PATCH' => Http::response(['data' => [
                    'id' => '900', 'status' => 'confirmado', 'status_label' => 'Confirmado',
                    'starts_at' => '2026-10-08T15:30:00-03:00', 'ends_at' => '2026-10-08T16:00:00-03:00',
                    'service' => ['id' => '10', 'name' => 'Avaliação ortodôntica'],
                    'professional' => ['id' => '20', 'name' => 'Dra. Ana'],
                ]]),
                str_ends_with($path, '/appointments') && $request->method() === 'POST' => Http::response(['data' => [
                    'id' => '900', 'status' => 'confirmado', 'status_label' => 'Confirmado',
                    'starts_at' => '2026-10-08T17:30:00+00:00', 'ends_at' => '2026-10-08T18:00:00+00:00',
                    'price' => '75.50', 'establishment_address' => 'Rua Central, 10 - São Paulo/SP',
                    'service' => ['id' => '10', 'name' => 'Avaliação ortodôntica'],
                    'professional' => ['id' => '20', 'name' => 'Dra. Ana'],
                ], 'meta' => ['idempotent_replay' => false]], 201),
                str_contains($path, '/customers/501/appointments') => Http::response(['data' => [[
                    'id' => '900', 'status' => 'confirmado', 'status_label' => 'Confirmado',
                    'starts_at' => '2026-10-08T14:30:00-03:00', 'ends_at' => '2026-10-08T15:00:00-03:00',
                    'service' => ['id' => '10', 'name' => 'Avaliação ortodôntica'],
                    'professional' => ['id' => '20', 'name' => 'Dra. Ana'],
                ]]]),
                default => Http::response(['data' => []]),
            };
        });

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()->assertSee('Agenda Integrada')->assertSee('Agendar')->assertSee('schedulingCardStatus')
            ->assertSee('data-scheduling-edit-next', false)->assertSee('Salvar alterações');
        $this->actingAs($user)->getJson(route('conversations.scheduling.state', $conversation))
            ->assertOk()->assertJsonPath('data.linked', false)->assertJsonCount(0, 'data.appointments');
        $search = $this->actingAs($user)->getJson(route('conversations.scheduling.customers.search', [$conversation, 'q' => '5511999999999']))
            ->assertOk()->assertJsonPath('data.0.id', '501');
        $customer = $search->json('data.0');
        $this->actingAs($user)->postJson(route('conversations.scheduling.customer-link.store', $conversation), $customer)->assertOk();
        $this->assertDatabaseHas('external_references', ['organization_id' => $conversation->organization_id,
            'entity_type' => Contact::class, 'entity_id' => $conversation->contact_id, 'external_id' => '501']);

        $this->actingAs($user)->postJson(route('conversations.scheduling.customer-link.store', $conversation), $customer)->assertOk();
        $this->assertDatabaseCount('external_references', 1);
        $this->assertDatabaseCount('conversation_events', 1);

        $this->actingAs($user)->postJson(route('conversations.scheduling.appointments.store', $conversation), [
            'service_id' => 10, 'professional_id' => 20, 'starts_at' => '2026-10-08T14:30:00-03:00',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertCreated()->assertJsonPath('data.id', '900')
            ->assertJsonPath('data.confirmation_message', 'Olá, Cliente. Seu agendamento de Avaliação ortodôntica foi confirmado para 08/10/2026 às 14:30 com Dra. Ana. Valor: R$ 75,50. Endereço: Rua Central, 10 - São Paulo/SP.');
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $conversation->id, 'event_type' => 'appointment.created', 'user_id' => $user->id]);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->actingAs($user)->getJson(route('conversations.scheduling.state', $conversation))
            ->assertOk()->assertJsonPath('data.appointments.0.id', '900')
            ->assertJsonPath('data.appointments.0.status_label', 'Confirmado');
        $this->actingAs($user)->patchJson(route('conversations.scheduling.appointments.update', [$conversation, 'appointment' => '900']), [
            'service_id' => 10,
            'professional_id' => 20,
            'starts_at' => '2026-10-08T15:30:00-03:00',
        ])->assertOk()->assertJsonPath('data.id', '900')->assertJsonPath('data.starts_at', '2026-10-08T15:30:00-03:00');
        $this->assertDatabaseHas('conversation_events', ['conversation_id' => $conversation->id, 'event_type' => 'appointment.updated', 'user_id' => $user->id]);
        Http::assertSent(fn ($request) => $request->hasHeader('X-ERPRO-TENANT-ID', $conversation->organization->licensing_external_id));
        Http::assertSent(fn ($request) => $request->hasHeader('X-ERPRO-TIMESTAMP') && $request->hasHeader('X-ERPRO-SIGNATURE'));
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments') && $request->hasHeader('Idempotency-Key'));
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments/900') && $request->method() === 'PATCH');
    }

    public function test_empty_availability_conflict_and_timeout_have_human_responses(): void
    {
        [$conversation, $user] = $this->conversation();
        $this->link($conversation, '501');
        Http::fake([
            '*/availability*' => Http::response(['data' => [], 'timezone' => 'America/Sao_Paulo']),
            '*/appointments' => Http::response(['error' => ['code' => 'slot_conflict']], 409),
        ]);
        $this->actingAs($user)->getJson(route('conversations.scheduling.availability', [$conversation,
            'service_id' => 10, 'professional_id' => 20, 'date' => '2026-10-08']))->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($user)->postJson(route('conversations.scheduling.appointments.store', $conversation), [
            'service_id' => 10, 'professional_id' => 20, 'starts_at' => '2026-10-08T14:30:00-03:00', 'idempotency_key' => (string) Str::uuid(),
        ])->assertConflict()->assertJsonPath('message', 'Esse horário acabou de ficar indisponível. Atualizamos os horários para você escolher outro.');

        Http::fake(fn () => Http::failedConnection());
        $this->actingAs($user)->getJson(route('conversations.scheduling.services', $conversation))
            ->assertStatus(503)->assertJsonPath('message', 'O ERPRO está indisponível no momento. Tente novamente em instantes.');
    }

    public function test_pilot_confirmation_is_queued_only_once_for_replayed_booking(): void
    {
        [$conversation, $user] = $this->conversation();
        $this->link($conversation, '501');
        config()->set('mobile.pilot_organization_ids', [$conversation->organization_id]);
        config()->set('event_engine.enabled', true);
        Queue::fake();
        Http::fake(['*/appointments' => Http::response(['data' => [
            'id' => '901', 'price' => '75.50', 'establishment_address' => 'Rua Central, 10',
            'service' => ['name' => 'Corte'], 'professional' => ['name' => 'Ana'],
        ], 'meta' => ['idempotent_replay' => false]], 201)]);

        $payload = ['service_id' => 10, 'professional_id' => 20,
            'starts_at' => '2026-10-08T14:30:00-03:00', 'idempotency_key' => (string) Str::uuid()];
        $this->actingAs($user)->postJson(route('conversations.scheduling.appointments.store', $conversation), $payload)
            ->assertCreated()->assertJsonPath('data.confirmation_delivery', 'pending');
        $this->actingAs($user)->postJson(route('conversations.scheduling.appointments.store', $conversation), $payload)
            ->assertCreated();

        $this->assertDatabaseCount('conversation_messages', 1);
        $this->assertDatabaseHas('conversation_messages', ['conversation_id' => $conversation->id,
            'outbound_source' => 'automation', 'outbound_purpose' => 'transactional']);
        $this->assertStringContainsString('Valor: R$ 75,50. Endereço: Rua Central, 10.',
            (string) $conversation->messages()->firstOrFail()->body);
    }

    public function test_customer_creation_links_the_remote_customer_without_duplicate_references(): void
    {
        [$conversation, $user] = $this->conversation();
        Http::fake(['*/customers' => Http::response(['data' => [
            'id' => '501', 'name' => 'Cliente ERPRO', 'phone' => '5511999999999', 'email' => 'cliente@example.test',
        ], 'meta' => ['existing_customer' => true]])]);

        $payload = [
            'name' => 'Cliente ERPRO', 'phone' => '5511999999999',
            'email' => 'cliente@example.test', 'confirmed' => true,
        ];
        $this->actingAs($user)->postJson(route('conversations.scheduling.customers.store', $conversation), $payload)
            ->assertCreated()->assertJsonPath('data.id', '501');
        $this->actingAs($user)->postJson(route('conversations.scheduling.customers.store', $conversation), $payload)
            ->assertCreated()->assertJsonPath('data.id', '501');

        $this->assertDatabaseCount('external_references', 1);
        $this->assertDatabaseCount('conversation_events', 1);
    }

    public function test_contact_link_and_conversation_access_are_tenant_isolated(): void
    {
        [$conversationA, $userA] = $this->conversation();
        [$conversationB, $userB] = $this->conversation();
        Http::fake(['*/customers/other' => Http::response(['message' => 'Cliente não encontrado.'], 404)]);
        $this->actingAs($userA)->postJson(route('conversations.scheduling.customer-link.store', $conversationB), [
            'id' => 'other', 'name' => 'Outro tenant',
        ])->assertForbidden();
        $this->assertDatabaseMissing('external_references', ['organization_id' => $conversationB->organization_id, 'external_id' => 'other']);

        $this->actingAs($userA)->postJson(route('conversations.scheduling.customer-link.store', $conversationA), [
            'id' => 'other', 'name' => 'Outro tenant',
        ])->assertNotFound();
        $this->assertDatabaseMissing('external_references', ['organization_id' => $conversationA->organization_id, 'external_id' => 'other']);

        $this->link($conversationA, 'same');
        $this->link($conversationB, 'same');
        $this->assertDatabaseCount('external_references', 2);
        $this->assertNotSame($userA->organization_id, $userB->organization_id);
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
