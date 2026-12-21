<?php

namespace Tests\Feature;

use App\Jobs\ConfirmGuidedGroupBooking;
use App\Models\AutomationWebhook;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\EventDelivery;
use App\Models\ExternalReference;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\ConversationAutomationState;
use App\Services\Messaging\ConversationAutomationStateResolver;
use App\Services\Messaging\EventEnvelopeFactory;
use App\Services\Scheduling\GuidedAudioInput;
use App\Services\Scheduling\ServicesAutomationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class GuidedSchedulingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        config(['scheduling.base_url' => 'https://erpro.example.test',
            'event_engine.erpro_saas_client_id' => 'client-test',
            'event_engine.erpro_saas_client_secret' => 'secret-test',
            'guided_scheduling.pilot_phone' => '5517997461609']);
    }

    public function test_full_flow_requires_confirmation_and_replay_does_not_duplicate_booking(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $this->assertNull(
            app(ServicesAutomationPolicy::class)->blockReason($conversation, $app),
            'The guided scheduling fixture must be commercially and operationally enabled.'
        );
        ExternalReference::create(['organization_id' => $organization->id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
            'external_id' => '501']);
        $date = now()->addDays(2)->format('Y-m-d');
        Http::fake(function ($request) use ($date) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [['id' => '10', 'name' => 'Corte', 'price' => '45.00']]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Marinelle']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [[
                    'time' => '09:30', 'starts_at' => $date.'T09:30:00-03:00',
                ]]]),
                str_ends_with($path, '/appointments') => Http::response(['data' => [
                    'id' => '900', 'service' => ['name' => 'Corte'], 'professional' => ['name' => 'Marinelle'],
                    'starts_at_local' => $date.' 09:30', 'price' => '45.00',
                    'establishment_address' => 'Rua Teste, 10',
                ]], 201),
                default => Http::response([], 404),
            };
        });

        $first = $this->step($conversation, $app, 'Quero agendar');
        $this->assertSame('processed', $first->json('status'), json_encode($first->json()));
        $first->assertJsonPath('stage', 'service');
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'professional');
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'date');
        $this->step($conversation, $app, now()->addDays(2)->format('d/m/Y'))->assertJsonPath('stage', 'slot');
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'confirm');
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
        $confirm = $this->step($conversation, $app, 'CONFIRMAR')->assertJsonPath('stage', 'idle');
        $messageId = $confirm->json('reply_message_id');
        $this->assertStringContainsString('09:30', ConversationMessage::findOrFail($messageId)->body);
        $this->assertStringContainsString('R$ 45,00', ConversationMessage::findOrFail($messageId)->body);
        $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id,
            'message_id' => (int) data_get($conversation->fresh()->metadata, 'guided_scheduling.last_message_id'),
        ], $this->headers($app))
            ->assertJsonPath('status', 'duplicate_event')
            ->assertJsonPath('processed', false)
            ->assertJsonPath('block_reason', 'duplicate_event');
        $this->assertSame(1, Http::recorded(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'))->count());
        $this->assertSame(1, ConversationMessage::where('body', 'like', '%Agendamento confirmado%')->count());
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments')
            && $request->hasHeader('Idempotency-Key') && $request['customer_id'] === 501);
    }

    public function test_opted_in_guest_booking_reserves_with_contact_data_and_replay_is_safe(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['guest_booking_enabled' => true],
        ])]);
        $date = now('America/Sao_Paulo')->addDays(2)->format('Y-m-d');
        $conversation->update(['requires_human' => false, 'bot_enabled' => true, 'metadata' => ['guided_scheduling' => [
            'stage' => 'confirm',
            'service' => ['id' => '10', 'name' => 'Corte'],
            'professional' => ['id' => '20', 'name' => 'Ana'],
            'date' => $date,
            'slot' => ['id' => $date.'T09:30:00-03:00', 'name' => '09:30'],
        ]]]);
        Http::fake([
            '*/appointments' => Http::response(['data' => [
                'id' => '901', 'customer_id' => null, 'customer_link_pending' => true, 'status' => 'agendado',
                'service' => ['name' => 'Corte'], 'professional' => ['name' => 'Ana'],
                'starts_at_local' => $date.' 09:30', 'price' => '25.00',
            ]], 201),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);

        $confirm = $this->step($conversation, $app, 'CONFIRMAR')->assertJsonPath('stage', 'idle');
        $reply = ConversationMessage::findOrFail($confirm->json('reply_message_id'));
        $this->assertStringContainsString('Horário reservado', $reply->body);
        $this->assertSame('901', data_get($conversation->fresh()->metadata, 'guided_scheduling.appointment_id'));
        $this->assertFalse((bool) $conversation->fresh()->requires_human);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments')
            && $request->hasHeader('Idempotency-Key')
            && ! array_key_exists('customer_id', $request->data())
            && $request['client_name'] === 'Cliente'
            && $request['client_phone'] === '5517997461609'
            && $request['contact_id'] === (string) $conversation->contact_id);
        $this->assertDatabaseMissing('external_references', ['organization_id' => $organization->id, 'entity_id' => $conversation->contact_id, 'resource_type' => 'customer']);
        $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id,
            'message_id' => (int) data_get($conversation->fresh()->metadata, 'guided_scheduling.last_message_id'),
        ], $this->headers($app))->assertJsonPath('status', 'duplicate_event');
        $this->assertSame(1, Http::recorded(fn ($request) => str_ends_with($request->url(), '/appointments'))->count());
    }

    public function test_guest_booking_is_disabled_by_default_and_conflict_does_not_confirm(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $date = now('America/Sao_Paulo')->addDays(2)->format('Y-m-d');
        $state = [
            'stage' => 'confirm', 'service' => ['id' => '10', 'name' => 'Corte'],
            'professional' => ['id' => '20', 'name' => 'Ana'], 'date' => $date,
            'slot' => ['id' => $date.'T09:30:00-03:00', 'name' => '09:30'],
        ];
        $conversation->update(['requires_human' => false, 'bot_enabled' => true, 'metadata' => ['guided_scheduling' => $state]]);
        Http::fake([
            '*/appointments' => Http::response(['message' => 'Ocupado'], 409),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);
        $this->step($conversation, $app, 'CONFIRMAR')->assertJsonPath('stage', 'idle');
        $this->assertTrue((bool) $conversation->fresh()->requires_human);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/appointments'));

        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['guest_booking_enabled' => true],
        ])]);
        // The previous HTTP request saved the handoff using a separate model instance.
        $conversation->refresh()->update(['metadata' => ['guided_scheduling' => $state], 'requires_human' => false, 'bot_enabled' => true]);
        $reply = $this->step($conversation, $app, 'CONFIRMAR')->assertJsonPath('stage', 'date');
        $this->assertStringContainsString('Horário indisponível', ConversationMessage::findOrFail($reply->json('reply_message_id'))->body);
        $this->assertNull(data_get($conversation->fresh()->metadata, 'guided_scheduling.appointment_id'));
    }

    public function test_other_tenant_is_rejected_and_sender_is_not_restricted_by_pilot_number(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        config(['guided_scheduling.pilot_organization_id' => $organization->id]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true, 'plan' => 'pro']);
        $foreign = IntegrationApplication::create(['organization_id' => $other->id, 'name' => 'n8n',
            'client_id' => 'other', 'secret_hash' => hash('sha256', 'test-secret'),
            'allowed_origins' => [],
            'permissions' => ['messages:send'], 'is_active' => true]);
        $message = $this->incoming($conversation, 'agendar');
        $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id,
        ], $this->headers($foreign))->assertNotFound();
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            'https://example.test/message/sendButtons/*' => Http::response([], 404),
            'https://example.test/message/sendText/*' => Http::response(['key' => ['id' => 'provider-1']]),
        ]);
        config(['guided_scheduling.pilot_phone' => '5511000000000', 'guided_scheduling.restrict_pilot_phone' => true]);
        $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id,
        ], $this->headers($app))->assertJsonPath('status', 'processed')->assertJsonPath('stage', 'service');
    }

    public function test_natural_request_keeps_tomorrow_afternoon_through_service_and_professional(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        Http::fake(function ($request) use ($date) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Marinelle']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [
                    ['time' => '09:30', 'starts_at' => $date.'T09:30:00-03:00'],
                    ['time' => '15:30', 'starts_at' => $date.'T15:30:00-03:00'],
                ]]),
                default => Http::response([], 404),
            };
        });

        $this->step($conversation, $app, 'Tem horário disponível pra amanhã de tarde?')
            ->assertJsonPath('stage', 'service');
        $this->step($conversation, $app, 'Quero cortar o cabelo')->assertJsonPath('stage', 'professional');
        $reply = $this->step($conversation, $app, '1')->assertJsonPath('stage', 'slot');
        $text = ConversationMessage::findOrFail($reply->json('reply_message_id'))->body;
        $this->assertStringContainsString('15:30', $text);
        $this->assertStringNotContainsString('09:30', $text);
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/availability')
            && $request['date'] === $date);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_natural_request_with_catalog_service_skips_service_menu_and_preserves_period(): void
    {
        [, $conversation, $app] = $this->fixture();
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        Http::fake(function ($request) use ($date) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [
                    ['id' => '10', 'name' => 'Corte'], ['id' => '11', 'name' => 'Barba'],
                    ['id' => '12', 'name' => 'Corte + barba'],
                ]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Lucas']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [
                    ['time' => '09:30', 'starts_at' => $date.'T09:30:00-03:00'],
                    ['time' => '15:30', 'starts_at' => $date.'T15:30:00-03:00'],
                ]]),
                default => Http::response([], 404),
            };
        });

        $first = $this->step($conversation, $app, 'Queria cortar cabelo e fazer a barba amanhã de tarde, tem horário?')
            ->assertJsonPath('stage', 'professional');
        $this->assertStringContainsString('Corte + barba', ConversationMessage::findOrFail($first->json('reply_message_id'))->body);
        $reply = $this->step($conversation, $app, '1')->assertJsonPath('stage', 'slot');
        $text = ConversationMessage::findOrFail($reply->json('reply_message_id'))->body;
        $this->assertStringContainsString('15:30', $text);
        $this->assertStringNotContainsString('09:30', $text);
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/professionals')
            && $request['service_id'] === '12');
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_natural_service_request_without_scheduling_keyword_is_not_ignored(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [
                    ['id' => '12', 'name' => 'Corte + barba'],
                ]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [
                    ['id' => '20', 'name' => 'Lucas'],
                ]]),
                default => Http::response([], 404),
            };
        });

        $response = $this->step(
            $conversation,
            $app,
            'Bom dia, tudo bem? Quero cortar o cabelo e fazer a barba na segunda de tarde após as 14h.',
        );

        $response
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('processed', true)
            ->assertJsonPath('stage', 'professional');
        $this->assertStringContainsString(
            'Corte + barba',
            ConversationMessage::findOrFail($response->json('reply_message_id'))->body,
        );
    }

    public function test_customer_weekday_overrides_a_divergent_structured_date(): void
    {
        $this->travelTo('2026-12-01 12:00:00');

        [, $conversation, $app] = $this->fixture();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [
                    ['id' => '12', 'name' => 'Corte'],
                ]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [
                    ['id' => '20', 'name' => 'Joaozinho'],
                ]]),
                str_ends_with($path, '/availability') && $request['date'] === '2026-12-07' => Http::response(['data' => [
                    ['time' => '09:00', 'starts_at' => '2026-12-07T09:00:00-03:00'],
                ]]),
                str_ends_with($path, '/availability') => Http::response(['data' => []]),
                str_contains($path, '/message/sendText/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                default => Http::response([], 404),
            };
        });

        $first = $this->stepWithInterpretation(
            $conversation,
            $app,
            'Tem horário para cortar o cabelo na próxima segunda com o Joaozinho?',
            [
                'schema_version' => 1,
                'intent' => 'scheduling',
                'entities' => [
                    'service_query' => 'corte de cabelo',
                    'professional_query' => 'Joaozinho',
                    'professional_preference' => 'named',
                    'date' => '2026-12-03',
                ],
            ],
        );

        $first->assertJsonPath('stage', 'professional');
        $second = $this->step($conversation, $app, '1');
        $second->assertJsonPath('stage', 'slot');
        $text = ConversationMessage::findOrFail($second->json('reply_message_id'))->body;
        $this->assertStringContainsString('07/12/2026', $text);
        $this->assertStringContainsString('09:00', $text);
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/availability')
            && $request['date'] === '2026-12-07');
    }

    public function test_structured_temporal_alternatives_are_presented_and_resumed_without_returning_to_menu(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake(function ($request) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [
                    ['id' => '12', 'name' => 'Corte + barba'],
                ]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [
                    ['id' => '20', 'name' => 'Lucas'],
                    ['id' => '21', 'name' => 'Marina'],
                ]]),
                str_ends_with($path, '/availability') && $request['date'] === '2026-12-07' && (int) $request['professional_id'] === 20 => Http::response(['data' => [
                    ['time' => '13:30', 'starts_at' => '2026-12-07T13:30:00-03:00'],
                    ['time' => '14:00', 'starts_at' => '2026-12-07T14:00:00-03:00'],
                    ['time' => '15:30', 'starts_at' => '2026-12-07T15:30:00-03:00'],
                ]]),
                str_ends_with($path, '/availability') && $request['date'] === '2026-12-07' => Http::response(['data' => [
                    ['time' => '14:30', 'starts_at' => '2026-12-07T14:30:00-03:00'],
                    ['time' => '15:00', 'starts_at' => '2026-12-07T15:00:00-03:00'],
                ]]),
                str_ends_with($path, '/availability') && (int) $request['professional_id'] === 20 => Http::response(['data' => [
                    ['time' => '09:00', 'starts_at' => '2026-12-01T09:00:00-03:00'],
                    ['time' => '10:00', 'starts_at' => '2026-12-01T10:00:00-03:00'],
                    ['time' => '10:30', 'starts_at' => '2026-12-01T10:30:00-03:00'],
                ]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [
                    ['time' => '08:30', 'starts_at' => '2026-12-01T08:30:00-03:00'],
                    ['time' => '09:30', 'starts_at' => '2026-12-01T09:30:00-03:00'],
                ]]),
                str_contains($path, '/message/sendText/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                default => Http::response([], 404),
            };
        });

        $first = $this->stepWithInterpretation($conversation, $app,
            'Bom dia, tudo bem? Quero cortar o cabelo e a barba na segunda de tarde após as 14h ou na terça de manhã até às 10h',
            [
                'schema_version' => 1,
                'intent' => 'scheduling',
                'entities' => [
                    'service_query' => 'cabelo e barba',
                    'temporal_alternatives' => [
                        ['date' => '2026-12-07', 'date_expression' => 'segunda', 'period' => 'afternoon', 'time' => '14:00', 'time_relation' => 'after'],
                        ['date' => '2026-12-01', 'date_expression' => 'terça', 'period' => 'morning', 'time' => '10:00', 'time_relation' => 'before'],
                    ],
                ],
            ]);
        $first->assertJsonPath('stage', 'slot')->assertJsonPath('processed', true);
        $firstText = ConversationMessage::findOrFail($first->json('reply_message_id'))->body;
        $this->assertStringContainsString('Tenho estes horários para Segunda (07/12), à tarde, após 14:00', $firstText);
        $this->assertStringContainsString('*1.* 14:00 com Lucas', $firstText);
        $this->assertStringContainsString('*2.* 14:30 com Marina', $firstText);
        $this->assertStringContainsString('*3.* 15:00 com Marina', $firstText);
        $this->assertStringNotContainsString('13:30', $firstText);
        $this->assertStringContainsString('OUTRA OPÇÃO', $firstText);

        $second = $this->stepWithInterpretation($conversation, $app, 'OUTRA OPÇÃO', [
            'schema_version' => 1,
            'intent' => 'unknown',
            'entities' => ['option_index' => null],
        ]);
        $second->assertJsonPath('stage', 'slot')->assertJsonPath('processed', true);
        $secondText = ConversationMessage::findOrFail($second->json('reply_message_id'))->body;
        $this->assertStringContainsString('Tenho estes horários para Terça (01/12), de manhã, até 10:00', $secondText);
        $this->assertStringContainsString('*1.* 08:30 com Marina', $secondText);
        $this->assertStringContainsString('*2.* 09:00 com Lucas', $secondText);
        $this->assertStringContainsString('*3.* 09:30 com Marina', $secondText);
        $this->assertStringNotContainsString('10:30', $secondText);

        $third = $this->stepWithInterpretation($conversation, $app, '1', [
            'schema_version' => 1,
            'intent' => 'continuation',
            'entities' => ['option_index' => 1],
        ]);
        $third->assertJsonPath('stage', 'confirm')->assertJsonPath('processed', true);
        $thirdText = ConversationMessage::findOrFail($third->json('reply_message_id'))->body;
        $this->assertStringContainsString('Marina', $thirdText);
        $this->assertStringContainsString('01/12/2026', $thirdText);
        $this->assertStringContainsString('08:30', $thirdText);
    }

    public function test_guided_request_can_take_over_queue_after_human_department_transfer(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $human = User::factory()->create(['organization_id' => $organization->id]);
        $conversation->events()->create([
            'organization_id' => $organization->id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $human->id,
            'event_type' => 'conversation.transferred_department',
            'description' => 'Transferido para a fila.',
            'from_user_id' => $human->id,
        ]);
        $resolver = app(ConversationAutomationStateResolver::class);
        $this->assertSame(ConversationAutomationState::HumanPending, $resolver->resolve($conversation->fresh()));

        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            'https://example.test/message/sendButtons/*' => Http::response(['key' => ['id' => 'provider-buttons-1']]),
            'https://example.test/message/sendText/*' => Http::response(['key' => ['id' => 'provider-1']]),
        ]);
        $replyId = $this->step($conversation, $app, 'agendar')->assertJsonPath('stage', 'service')
            ->json('reply_message_id');
        $this->assertSame([true, false, true], [
            (bool) $conversation->fresh()->bot_enabled,
            (bool) $conversation->fresh()->requires_human,
            (int) data_get($conversation->fresh()->metadata, 'guided_scheduling.last_message_id') > 0,
        ]);
        $this->assertNull($conversation->fresh()->assigned_user_id);
        $this->assertSame('waiting', $conversation->fresh()->status);
        $this->assertSame(ConversationAutomationState::AutomationActive, $resolver->resolve($conversation->fresh()));
        $this->assertStringContainsString("*1.* Corte\n\nDigite", ConversationMessage::findOrFail($replyId)->body);
        $this->assertNotSame('suppressed', ConversationMessage::findOrFail($replyId)->status);

        $conversation->fresh()->forceFill(['bot_enabled' => false, 'requires_human' => true])->save();
        $this->assertSame(ConversationAutomationState::HumanPending, $resolver->resolve($conversation->fresh()));
    }

    public function test_greeting_shows_verified_future_booking_and_menu(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        ExternalReference::create(['organization_id' => $organization->id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
            'external_id' => '501', 'metadata' => ['phone' => '5517997461609']]);
        Http::fake(['*/customers/501/appointments' => Http::response(['data' => [[
            'id' => '900', 'status' => 'confirmado', 'service' => ['name' => 'Corte'],
            'professional' => ['name' => 'Lucas'], 'starts_at_local' => now('America/Sao_Paulo')->addDay()->format('Y-m-d').' 14:00',
        ]]]), 'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]])]);
        $reply = $this->step($conversation, $app, 'Bom dia!')->assertJsonPath('stage', 'home');
        $text = ConversationMessage::findOrFail($reply->json('reply_message_id'))->body;
        $this->assertStringContainsString('👋 *Olá!*', $text);
        $this->assertStringContainsString("📅 *Seu próximo agendamento*\n\n", $text);
        $this->assertStringContainsString('• *Corte*', $text);
        $this->assertStringContainsString('Corte', $text);
        $this->assertStringContainsString('14:00', $text);
        $this->assertStringContainsString('Meus agendamentos', $text);
        $this->assertStringContainsString("\n\n*Escolha uma opção*\n\n", $text);
        $this->step($conversation, $app, '2')->assertJsonPath('stage', 'home');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'erpro.example.test') && $request->method() !== 'GET');
    }

    public function test_company_pilot_can_receive_other_numbers_when_phone_restriction_is_disabled(): void
    {
        [, $conversation, $app] = $this->fixture();
        config(['guided_scheduling.pilot_phone' => '5511000000000', 'guided_scheduling.restrict_pilot_phone' => false]);
        Http::fake(['https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]])]);
        $this->step($conversation, $app, 'Bom dia')->assertJsonPath('status', 'processed')->assertJsonPath('stage', 'home');
    }

    public function test_structured_block_reasons_prevent_processing_without_mutation(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $human = User::factory()->create(['organization_id' => $organization->id]);

        $conversation->update(['assigned_user_id' => $human->id]);
        $this->step($conversation, $app, 'agendar')
            ->assertJsonPath('processed', false)
            ->assertJsonPath('block_reason', 'assigned_to_human');

        $conversation->update([
            'assigned_user_id' => null,
            'requires_human' => true,
            'metadata' => ['guided_scheduling' => ['handoff' => true]],
        ]);
        $this->step($conversation, $app, 'agendar')
            ->assertJsonPath('processed', false)
            ->assertJsonPath('block_reason', 'human_handoff_active');

        $conversation->update(['requires_human' => false, 'metadata' => []]);
        $conversation->whatsappInstance->update(['status' => 'disconnected']);
        $this->step($conversation, $app, 'agendar')
            ->assertJsonPath('processed', false)
            ->assertJsonPath('block_reason', 'channel_inactive');

        $conversation->whatsappInstance->update(['status' => 'connected']);
        $organization->update(['settings' => array_replace_recursive($organization->settings ?? [], [
            'feature_entitlements' => ['automation' => false],
        ])]);
        $this->step($conversation->fresh(), $app, 'agendar')
            ->assertJsonPath('processed', false)
            ->assertJsonPath('block_reason', 'entitlement_denied');

        $this->assertNull(data_get($conversation->fresh()->metadata, 'guided_scheduling.last_message_id'));
    }

    public function test_unverified_contact_receives_menu_without_disclosing_bookings_and_handoff_stays_paused(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake(['https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]])]);
        $reply = $this->step($conversation, $app, 'Olá')->assertJsonPath('stage', 'home');
        $this->assertStringContainsString('Agendar horário', ConversationMessage::findOrFail($reply->json('reply_message_id'))->body);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'erpro.example.test'));
        $this->step($conversation, $app, '4')->assertJsonPath('stage', 'idle');
        $this->assertTrue((bool) $conversation->fresh()->requires_human);
        $this->step($conversation, $app, 'Bom dia')
            ->assertJsonPath('status', 'blocked')
            ->assertJsonPath('block_reason', 'human_handoff_active');
    }

    public function test_greeting_keeps_unfinished_session_and_does_not_create_booking(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake(['https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]])]);
        $conversation->forceFill(['requires_human' => false, 'bot_enabled' => true, 'metadata' => ['guided_scheduling' => [
            'stage' => 'date', 'service' => ['id' => 10, 'name' => 'Corte'],
            'professional' => ['id' => 20, 'name' => 'Lucas'], 'updated_at' => now()->toISOString(),
        ]]])->save();
        $this->step($conversation, $app, 'Boa tarde')->assertJsonPath('stage', 'resume');
        $this->assertSame('date', data_get($conversation->fresh()->metadata, 'guided_scheduling.resume_state.stage'));
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'date');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'erpro.example.test'));
    }

    public function test_shadow_context_is_tenant_scoped_and_exposes_only_bounded_scheduling_state(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $conversation->update(['metadata' => ['guided_scheduling' => [
            'version' => 4,
            'generation' => 2,
            'stage' => 'slot',
            'service' => ['id' => 10, 'name' => 'Corte'],
            'professional' => ['id' => 20, 'name' => 'Marinelle'],
            'requested_date' => '2026-12-02',
            'requested_period' => 'afternoon',
            'offer' => ['id' => 'offer-1'],
        ]]]);

        $this->getJson('/api/v1/integrations/guided-scheduling/conversations/'.$conversation->id.'/context', $this->headers($app))
            ->assertOk()
            ->assertJson([
                'schema_version' => 1,
                'organization_id' => $organization->id,
                'conversation_id' => $conversation->id,
                'context_version' => 4,
                'generation' => 2,
                'stage' => 'slot',
                'automation_allowed' => true,
                'automation_block_reason' => null,
                'shadow_interpretation_allowed' => true,
                'shadow_block_reason' => null,
                'service' => 'Corte',
                'professional' => 'Marinelle',
                'requested_date' => '2026-12-02',
                'requested_period' => 'afternoon',
                'pending_offer_id' => 'offer-1',
            ]);

        $other = Organization::create(['name' => 'Outro tenant', 'is_active' => true, 'plan' => 'pro']);
        $foreign = Conversation::create([
            'organization_id' => $other->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'current_department_id' => $conversation->current_department_id,
            'status' => 'waiting',
            'origin' => 'whatsapp',
        ]);
        $this->getJson('/api/v1/integrations/guided-scheduling/conversations/'.$foreign->id.'/context', $this->headers($app))
            ->assertNotFound();
    }

    public function test_structured_interpretation_shadow_validates_without_mutating_or_sending(): void
    {
        [, $conversation, $app] = $this->fixture();
        $conversation->update(['metadata' => ['guided_scheduling' => [
            'version' => 3,
            'generation' => 1,
            'stage' => 'date',
            'service' => ['id' => 10, 'name' => 'Corte'],
        ]]]);
        $message = $this->incoming($conversation, 'Amanhã à tarde');
        $before = $conversation->fresh()->metadata;
        $payload = $this->structuredPayload($conversation, $message, 3);
        $payload['interpretation']['source'] = 'rules_and_ai';

        $headers = $this->headers($app) + ['Idempotency-Key' => $payload['event_id']];
        $this->postJson('/api/v1/integrations/guided-scheduling/interpretations', $payload, $headers)
            ->assertOk()
            ->assertJson([
                'schema_version' => 1,
                'event_id' => $payload['event_id'],
                'processed' => false,
                'status' => 'shadow_validated',
                'stage' => 'date',
                'context_version' => 3,
                'reply_message_id' => null,
            ]);
        $this->assertSame($before, $conversation->fresh()->metadata);
        $this->assertSame(1, ConversationMessage::where('conversation_id', $conversation->id)->count());
        Http::assertNothingSent();

        $stale = $payload;
        $stale['expected_context_version'] = 2;
        $this->postJson('/api/v1/integrations/guided-scheduling/interpretations', $stale, $headers)
            ->assertConflict()
            ->assertJsonPath('reason', 'stale_context')
            ->assertJsonPath('context_version', 3);

        $wrongTenant = $payload;
        $wrongTenant['organization_id'] = $conversation->organization_id + 1;
        $this->postJson('/api/v1/integrations/guided-scheduling/interpretations', $wrongTenant, $headers)
            ->assertForbidden();
    }

    public function test_shadow_interpretation_remains_available_while_live_engine_is_not_external(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_replace_recursive($organization->settings ?? [], [
            'automation_engine' => 'internal',
        ])]);
        $message = $this->incoming($conversation, 'Quero cabelo e barba na segunda');
        $payload = $this->structuredPayload($conversation, $message, 0);

        $this->getJson('/api/v1/integrations/guided-scheduling/conversations/'.$conversation->id.'/context', $this->headers($app))
            ->assertOk()
            ->assertJson([
                'automation_allowed' => false,
                'automation_block_reason' => 'automation_disabled',
                'shadow_interpretation_allowed' => true,
                'shadow_block_reason' => null,
            ]);

        $this->postJson(
            '/api/v1/integrations/guided-scheduling/interpretations',
            $payload,
            $this->headers($app) + ['Idempotency-Key' => $payload['event_id']]
        )
            ->assertOk()
            ->assertJsonPath('status', 'shadow_validated')
            ->assertJsonPath('processed', false);

        $human = User::factory()->create(['organization_id' => $organization->id]);
        $conversation->update(['assigned_user_id' => $human->id]);
        $this->getJson('/api/v1/integrations/guided-scheduling/conversations/'.$conversation->id.'/context', $this->headers($app))
            ->assertOk()
            ->assertJson([
                'shadow_interpretation_allowed' => false,
                'shadow_block_reason' => 'assigned_to_human',
            ]);
    }

    public function test_shadow_interpretation_preserves_operational_safety_boundaries(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $policy = app(ServicesAutomationPolicy::class);
        $human = User::factory()->create(['organization_id' => $organization->id]);

        $conversation->update(['assigned_user_id' => $human->id]);
        $this->assertSame('assigned_to_human', $policy->shadowBlockReason($conversation->fresh(), $app));

        $conversation->update([
            'assigned_user_id' => null,
            'requires_human' => true,
            'bot_enabled' => false,
            'metadata' => ['guided_scheduling' => ['handoff' => true]],
        ]);
        $this->assertSame('human_handoff_active', $policy->shadowBlockReason($conversation->fresh(), $app));

        $conversation->update([
            'requires_human' => false,
            'bot_enabled' => true,
        ]);
        $this->assertNull($policy->blockReason($conversation->fresh(), $app));
        $this->assertNull($policy->shadowBlockReason($conversation->fresh(), $app));
        $this->getJson('/api/v1/integrations/guided-scheduling/conversations/'.$conversation->id.'/context', $this->headers($app))
            ->assertOk()
            ->assertJson([
                'automation_allowed' => true,
                'automation_block_reason' => null,
                'shadow_interpretation_allowed' => true,
                'shadow_block_reason' => null,
            ]);

        $conversation->update(['metadata' => []]);
        $conversation->whatsappInstance->update(['status' => 'disconnected']);
        $this->assertSame('channel_inactive', $policy->shadowBlockReason($conversation->fresh(), $app));

        $conversation->whatsappInstance->update(['status' => 'connected']);
        $organization->update(['settings' => array_replace_recursive($organization->settings ?? [], [
            'feature_entitlements' => ['automation' => false],
        ])]);
        $this->assertSame('entitlement_denied', $policy->shadowBlockReason($conversation->fresh(), $app));

        $organization->update(['settings' => array_replace_recursive($organization->settings ?? [], [
            'feature_entitlements' => ['automation' => true],
        ])]);
        $app->update(['is_active' => false]);
        $this->assertSame(
            'integration_application_denied',
            $policy->shadowBlockReason($conversation->fresh(), $app->fresh())
        );
    }

    public function test_guided_turn_increments_context_version(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);

        $this->step($conversation, $app, 'agendar')->assertJsonPath('stage', 'service');
        $this->assertSame(1, data_get($conversation->fresh()->metadata, 'guided_scheduling.version'));
        $this->step($conversation, $app, '99')->assertJsonPath('stage', 'service');
        $this->assertSame(2, data_get($conversation->fresh()->metadata, 'guided_scheduling.version'));
    }

    public function test_date_prompt_accepts_short_answers_and_exposes_versioned_actions(): void
    {
        [, $conversation, $app] = $this->fixture();
        $conversation->whatsappInstance->update([
            'settings' => ['interactive_buttons_enabled' => true],
        ]);
        $expectedDate = now('America/Sao_Paulo')->day(3);
        if ($expectedDate->isBefore(now('America/Sao_Paulo')->startOfDay())) {
            $expectedDate = $expectedDate->addMonth();
        }
        Http::fake(function ($request) use ($expectedDate) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Marinelle']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [[
                    'time' => '14:30', 'starts_at' => $expectedDate->format('Y-m-d').'T14:30:00-03:00',
                ]]]),
                str_contains($path, '/message/sendButtons/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                str_contains($path, '/message/sendText/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                default => Http::response([], 404),
            };
        });

        $service = $this->step($conversation, $app, 'agendar')->assertJsonPath('stage', 'service');
        $serviceMessage = ConversationMessage::findOrFail($service->json('reply_message_id'));
        $serviceButton = data_get($serviceMessage->payload, 'interactive.options.0.id');
        $this->assertSame('guided:service:1:choice-1', $serviceButton);

        $professional = $this->stepInteractive($conversation, $app, $serviceButton, 'Corte')
            ->assertJsonPath('stage', 'professional');
        $professionalButton = data_get(
            ConversationMessage::findOrFail($professional->json('reply_message_id'))->payload,
            'interactive.options.0.id',
        );
        $date = $this->stepInteractive($conversation, $app, $professionalButton, 'Marinelle')
            ->assertJsonPath('stage', 'date');
        $dateMessage = ConversationMessage::findOrFail($date->json('reply_message_id'));
        $this->assertSame('guided:date:3:tomorrow', data_get($dateMessage->payload, 'interactive.options.1.id'));

        $slot = $this->step($conversation, $app, '3')->assertJsonPath('stage', 'slot');
        $slotMessage = ConversationMessage::findOrFail($slot->json('reply_message_id'));
        $this->assertStringContainsString($expectedDate->format('d/m/Y'), $slotMessage->body);
        $this->assertSame('guided:slot:4:choice-1', data_get($slotMessage->payload, 'interactive.options.0.id'));
        Http::assertSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/availability')
            && $request['date'] === $expectedDate->format('Y-m-d'));
    }

    public function test_unrestricted_slots_show_full_day_with_versioned_pagination(): void
    {
        [, $conversation, $app] = $this->fixture();
        $day = now('America/Sao_Paulo')->addDays(2);
        $date = $day->format('Y-m-d');
        $times = ['08:00', '08:30', '09:00', '09:30', '10:00', '10:30', '11:00',
            '13:00', '13:30', '14:00', '15:00', '15:30', '16:00', '17:00'];
        Http::fake(function ($request) use ($date, $times) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/services') => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Lucas']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => array_map(
                    fn (string $time) => ['time' => $time, 'starts_at' => $date.'T'.$time.':00-03:00'],
                    $times,
                )]),
                str_contains($path, '/message/sendText/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                default => Http::response([], 404),
            };
        });

        $this->step($conversation, $app, 'agendar')->assertJsonPath('stage', 'service');
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'professional');
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'date');
        $first = $this->step($conversation, $app, $day->format('d/m/Y'))->assertJsonPath('stage', 'slot');
        $firstMessage = ConversationMessage::findOrFail($first->json('reply_message_id'));
        $this->assertStringContainsString('*10.* 14:00', $firstMessage->body);
        $this->assertStringContainsString('MAIS HORÁRIOS', $firstMessage->body);
        $this->assertCount(14, data_get($conversation->fresh()->metadata, 'guided_scheduling.slot_options'));
        $next = data_get($firstMessage->payload, 'interactive.options.0.id');
        $this->assertSame('guided:slot:4:next-slots', $next);

        $second = $this->stepInteractive($conversation, $app, $next, 'Mais horários')->assertJsonPath('stage', 'slot');
        $secondMessage = ConversationMessage::findOrFail($second->json('reply_message_id'));
        $this->assertStringContainsString('*4.* 17:00', $secondMessage->body);
        $this->assertStringContainsString('HORÁRIOS ANTERIORES', $secondMessage->body);

        $stale = $this->stepInteractive($conversation, $app, $next, 'Mais horários')->assertJsonPath('stage', 'slot');
        $this->assertStringContainsString('*4.* 17:00', ConversationMessage::findOrFail($stale->json('reply_message_id'))->body);
        $this->step($conversation, $app, 'HORÁRIOS ANTERIORES')->assertJsonPath('stage', 'slot');
        $this->step($conversation, $app, 'MAIS HORÁRIOS')->assertJsonPath('stage', 'slot');

        $confirm = $this->step($conversation, $app, '4')->assertJsonPath('stage', 'confirm');
        $this->assertStringContainsString('17:00', ConversationMessage::findOrFail($confirm->json('reply_message_id'))->body);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_completed_audio_uses_persisted_transcript_and_original_message_id(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'feature_overrides' => ['audio_transcription' => true],
        ])]);
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);
        $message = $this->incoming($conversation, '[audio]');
        $message->update(['message_type' => 'audio']);
        $payload = ['conversation_id' => $conversation->id, 'message_id' => $message->id];
        $endpoint = '/api/v1/integrations/guided-scheduling/events';
        $this->postJson($endpoint, $payload, $this->headers($app))->assertUnprocessable();

        $attachment = ConversationAttachment::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id, 'direction' => 'inbound',
            'media_type' => 'audio', 'mime_type' => 'audio/ogg', 'storage_path' => 'synthetic.ogg',
            'stored_name' => 'synthetic.ogg', 'display_name' => 'synthetic.ogg',
        ]);
        $transcription = ConversationAttachmentTranscription::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id, 'conversation_attachment_id' => $attachment->id,
            'status' => ConversationAttachmentTranscription::STATUS_COMPLETED, 'transcript' => 'agendar',
        ]);

        config(['event_engine.enabled' => true]);
        $hook = AutomationWebhook::create([
            'organization_id' => $organization->id, 'name' => 'Audio test',
            'event_name' => '*', 'environment' => 'testing', 'release_status' => 'homologation',
            'webhook_url' => 'https://n8n.example.test/audio', 'secret' => 'test-secret', 'is_active' => true,
        ]);
        $input = app(GuidedAudioInput::class);
        $input->publish($transcription);
        $this->assertSame(0, DomainEvent::where('type', GuidedAudioInput::EVENT)->count());
        $hook->update(['event_name' => GuidedAudioInput::EVENT]);
        $input->publish($transcription);
        $input->publish($transcription);
        $event = DomainEvent::where('type', GuidedAudioInput::EVENT)->sole();
        $envelope = app(EventEnvelopeFactory::class)->make($event);
        $this->assertSame('agendar', $envelope['data']['body']);
        $this->assertSame('audio', $envelope['data']['message_type']);
        $this->assertSame($message->id, $envelope['data']['id']);

        $this->postJson($endpoint, $payload, $this->headers($app))->assertOk()->assertJsonPath('stage', 'service');
        $this->postJson($endpoint, $payload, $this->headers($app))->assertOk()->assertJsonPath('status', 'duplicate_event');
        $this->assertSame($message->id, data_get($conversation->fresh()->metadata, 'guided_scheduling.last_message_id'));
        $this->assertSame('audio', $message->fresh()->message_type);
        $this->assertSame('[audio]', $message->fresh()->body);
        $this->incoming($conversation, 'Não quero mais');
        $this->assertNull(app(EventEnvelopeFactory::class)->make($event)['data']['body']);
    }

    public function test_delayed_audio_does_not_overwrite_newer_inbound_message(): void
    {
        [, $conversation, $app] = $this->fixture();
        $message = $this->incoming($conversation, '[audio]');
        $message->update(['message_type' => 'audio']);
        $this->incoming($conversation, 'Não quero mais');
        $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id,
        ], $this->headers($app))->assertOk()->assertJsonPath('block_reason', 'stale_audio');
    }

    public function test_individual_only_pilot_stops_multiple_request_without_booking(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true, 'individual_only_v1_enabled' => true],
        ])]);
        $conversation->update(['requires_human' => false, 'bot_enabled' => true]);
        Http::fake([
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);

        $response = $this->step($conversation, $app, 'Queria marcar um corte de cabelo para mim e para o meu pai')
            ->assertJsonPath('stage', 'idle');
        $this->assertStringContainsString('uma pessoa por vez', ConversationMessage::findOrFail($response->json('reply_message_id'))->body);
        $this->assertNull(data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $this->assertFalse((bool) $conversation->fresh()->requires_human);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_group_intake_collects_two_beneficiaries_with_shared_date_without_booking(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true],
        ])]);
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte'], ['id' => '11', 'name' => 'Barba']]]),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        $this->step($conversation, $app, 'Queria marcar um corte de cabelo para mim e para o meu pai')->assertJsonPath('stage', 'group_intake');
        $this->step($conversation, $app, 'Sim, amanhã')->assertJsonPath('stage', 'group_intake');
        $this->step($conversation, $app, 'Sim')->assertJsonPath('stage', 'group_intake');
        $reply = $this->step($conversation, $app, 'Corte e barba')->assertJsonPath('stage', 'group_intake');
        $group = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $this->assertSame('awaiting_human', $group['status']);
        $this->assertSame(['self', 'third_party'], array_column(array_column($group['requests'], 'beneficiary'), 'type'));
        $this->assertNotSame($group['requests'][0]['id'], $group['requests'][1]['id']);
        $this->assertSame([$date, $date], array_column($group['requests'], 'date'));
        $this->assertSame(['10'], array_column($group['requests'][0]['services'], 'id'));
        $this->assertSame(['10', '11'], array_column($group['requests'][1]['services'], 'id'));
        $this->assertTrue((bool) $conversation->fresh()->requires_human);
        $this->assertStringContainsString('Nenhum agendamento foi confirmado', ConversationMessage::findOrFail($reply->json('reply_message_id'))->body);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_group_intake_flag_is_disabled_by_default_and_explicit_group_requires_review(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            '*/professionals*' => Http::response(['data' => [['id' => '20', 'name' => 'Lucas']]]),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);
        $response = $this->step($conversation, $app, 'Queria marcar um corte de cabelo para mim e para o meu pai')->assertJsonPath('stage', 'idle');
        $this->assertNull(data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $this->assertNotNull(data_get($conversation->fresh()->metadata, 'guided_scheduling.group_review'));
        $this->assertTrue((bool) $conversation->fresh()->requires_human);
        $this->assertFalse((bool) $conversation->fresh()->bot_enabled);
        $this->assertStringContainsString('Nenhum novo horário foi confirmado', ConversationMessage::findOrFail($response->json('reply_message_id'))->body);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_semantic_group_extension_starts_only_a_draft_with_matching_context(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true, 'group_semantic_v2_enabled' => true],
        ])]);
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte'], ['id' => '11', 'name' => 'Barba']]]),
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
        ]);
        $message = $this->incoming($conversation, 'Quero marcar corte para mim e barba para Carlos');
        $payload = [
            'conversation_id' => $conversation->id, 'message_id' => $message->id, 'expected_context_version' => 1,
            'interpretation' => [
                'schema_version' => 1, 'intent' => 'scheduling', 'entities' => ['service_query' => 'corte'],
                'group_semantics' => ['schema_version' => 2, 'requests' => [
                    ['beneficiary_query' => 'mim', 'service_queries' => ['corte']],
                    ['beneficiary_query' => 'Carlos', 'service_queries' => ['barba']],
                ]],
            ],
        ];
        $endpoint = '/api/v1/integrations/guided-scheduling/events';
        $this->postJson($endpoint, $payload, $this->headers($app))->assertConflict();
        $payload['expected_context_version'] = 0;
        $this->postJson($endpoint, $payload, $this->headers($app))->assertOk()->assertJsonPath('stage', 'group_intake');
        $group = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $this->assertCount(2, $group['requests']);
        $this->assertSame('Carlos', $group['requests'][1]['semantic_hints']['beneficiary_query']);
        $this->assertSame([], $group['requests'][1]['services']);
        $this->assertArrayNotHasKey('identity', $group['requests'][1]);
        Http::assertNotSent(fn ($request) => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/appointments'));
    }

    public function test_customer_group_confirmation_requires_exact_code_and_persists_attempt_before_worker(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true, 'group_booking_enabled' => true, 'group_customer_confirmation_enabled' => true],
        ])]);
        ExternalReference::create(['organization_id' => $organization->id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer', 'external_id' => '501']);
        $starts = now()->addDay()->startOfDay()->addHours(12)->toIso8601String();
        $items = [
            ['customer_id' => 501, 'service_id' => 10, 'professional_id' => 20, 'starts_at' => $starts, 'expected_price' => '50.00',
                'expected_duration' => 30, 'beneficiary' => 'Você', 'service_name' => 'Corte', 'professional_name' => 'A'],
            ['customer_id' => 502, 'service_id' => 11, 'professional_id' => 21, 'starts_at' => $starts, 'expected_price' => '30.00',
                'expected_duration' => 30, 'beneficiary' => 'Pai', 'service_name' => 'Barba', 'professional_name' => 'B'],
        ];
        $offer = ['id' => (string) Str::uuid(), 'code' => 'AB1234CD', 'released_by' => 7, 'items' => $items, 'expires_at' => now()->addMinutes(5)->toISOString()];
        $conversation->update(['bot_enabled' => true, 'requires_human' => false, 'metadata' => ['guided_scheduling' => [
            'stage' => 'group_intake', 'version' => 3, 'updated_at' => now()->toISOString(), 'group' => [
                'status' => 'customer_offer', 'customer_offer' => $offer, 'requests' => [
                    ['beneficiary' => ['type' => 'self'], 'identity' => ['status' => 'operator_verified', 'customer_id' => '501']],
                    ['beneficiary' => ['type' => 'third_party'], 'identity' => ['status' => 'operator_verified', 'customer_id' => '502']],
                ],
            ],
        ]]]);
        Http::fake(['https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]])]);
        $this->step($conversation, $app, 'confirmar');
        Queue::assertNotPushed(ConfirmGuidedGroupBooking::class);
        $this->assertSame('customer_offer', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->step($conversation, $app, 'CONFIRMAR GRUPO AB1234CD');
        $state = data_get($conversation->fresh()->metadata, 'guided_scheduling');
        $this->assertSame('booking_pending', $state['group']['status']);
        $attempt = $state['group']['booking_attempt'];
        Queue::assertPushed(ConfirmGuidedGroupBooking::class, fn ($job) => $job->operationKey === $attempt['key']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/appointment-groups'));
        $this->step($conversation, $app, 'CONFIRMAR GRUPO AB1234CD')->assertJsonPath('block_reason', 'group_booking_reconciliation_pending');
        Queue::assertPushed(ConfirmGuidedGroupBooking::class, 1);
    }

    public function test_price_questions_preserve_group_intake_and_do_not_select_services(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true],
        ])]);
        Http::fake([
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
            '*/services' => Http::response(['data' => [
                ['id' => '10', 'name' => 'Cabelo', 'price' => '40.00', 'duration_minutes' => 30],
                ['id' => '11', 'name' => 'Barba', 'price' => '30.00', 'duration_minutes' => 20],
            ]]),
        ]);
        $this->step($conversation, $app, 'Quero marcar cabelo para mim e para meu pai')->assertJsonPath('stage', 'group_intake');
        $this->step($conversation, $app, 'Dias diferentes');
        $before = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $reply = $this->step($conversation, $app, 'Quanto custa a barba?')->assertJsonPath('stage', 'group_intake');
        $this->assertSame($before, data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $body = ConversationMessage::findOrFail($reply->json('reply_message_id'))->body;
        $this->assertStringContainsString('Barba — R$ 30,00', $body);
        $this->assertStringContainsString('20 min', $body);
        $this->assertStringContainsString('Para você, posso considerar Cabelo?', $body);
        $this->step($conversation, $app, 'Barba');
        $before = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $total = $this->step($conversation, $app, 'Quanto fica tudo?')->assertJsonPath('stage', 'group_intake');
        $this->assertSame($before, data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $body = ConversationMessage::findOrFail($total->json('reply_message_id'))->body;
        $this->assertStringContainsString('Subtotal dos beneficiários com valores conhecidos: R$ 30,00', $body);
        $this->assertStringContainsString('serviços ainda não escolhidos', $body);
        $this->step($conversation, $app, 'amanhã');
        $this->assertSame('service', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.step'));
        $this->assertSame(1, data_get($conversation->fresh()->metadata, 'guided_scheduling.group.active_index'));
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/appointments'));
    }

    public function test_catalog_question_preserves_group_and_resumes_current_beneficiary(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true],
        ])]);
        Http::fake([
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
            '*/services' => Http::response(['data' => [
                ['id' => '10', 'name' => 'Cabelo', 'price' => '40.00', 'duration_minutes' => 30],
                ['id' => '11', 'name' => 'Barba', 'price' => '30.00', 'duration_minutes' => 20],
            ]]),
        ]);
        $this->step($conversation, $app, 'Quero marcar cabelo para mim e para meu pai')->assertJsonPath('stage', 'group_intake');
        $this->step($conversation, $app, 'Dias diferentes');
        $before = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $reply = $this->step($conversation, $app, 'quais serviços tem?')->assertJsonPath('stage', 'group_intake');
        $this->assertSame($before, data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $body = ConversationMessage::findOrFail($reply->json('reply_message_id'))->body;
        $this->assertStringContainsString('Cabelo — R$ 40,00', $body);
        $this->assertStringContainsString('Barba — R$ 30,00', $body);
        $this->assertStringContainsString('Para você, posso considerar Cabelo?', $body);
        Http::assertNotSent(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/appointments'));
    }

    public function test_price_question_keeps_individual_service_and_professional_stage_even_if_catalog_intent(): void
    {
        [, $conversation, $app] = $this->fixture();
        Http::fake([
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
            '*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Cabelo', 'price' => '45.00']]]),
            '*/professionals*' => Http::response(['data' => [['id' => '20', 'name' => 'Lucas']]]),
        ]);
        $this->step($conversation, $app, 'Quero marcar cabelo')->assertJsonPath('stage', 'professional');
        $before = data_get($conversation->fresh()->metadata, 'guided_scheduling');
        $reply = $this->stepWithInterpretation($conversation, $app, 'Qual o valor do cabelo?', [
            'schema_version' => 1, 'intent' => 'catalog', 'entities' => ['service_query' => 'cabelo'],
        ])->assertOk()->assertJsonPath('stage', 'professional');
        $after = data_get($conversation->fresh()->metadata, 'guided_scheduling');
        $this->assertSame($before['service'], $after['service']);
        $this->assertSame($before['professionals'], $after['professionals']);
        $this->assertStringContainsString('R$ 45,00', ConversationMessage::findOrFail($reply->json('reply_message_id'))->body);
        $this->step($conversation, $app, '1')->assertJsonPath('stage', 'date');
    }

    public function test_unavailable_catalog_during_price_question_does_not_advance_group(): void
    {
        [$organization, $conversation, $app] = $this->fixture();
        $organization->update(['settings' => array_merge($organization->settings, [
            'services_automation' => ['group_intake_enabled' => true],
        ])]);
        Http::fake([
            'https://example.test/message/sendText/*' => fn () => Http::response(['key' => ['id' => (string) Str::uuid()]]),
            '*/services' => Http::sequence()
                ->push(['data' => [['id' => '10', 'name' => 'Cabelo', 'price' => '45.00']]])
                ->push([], 503),
        ]);
        $this->step($conversation, $app, 'Quero marcar cabelo para mim e para meu pai');
        $this->step($conversation, $app, 'Dias diferentes');
        $before = data_get($conversation->fresh()->metadata, 'guided_scheduling.group');
        $reply = $this->step($conversation, $app, 'Quanto custa o cabelo?')->assertJsonPath('stage', 'group_intake');
        $this->assertSame($before, data_get($conversation->fresh()->metadata, 'guided_scheduling.group'));
        $this->assertStringContainsString('Não consegui consultar os valores agora', ConversationMessage::findOrFail($reply->json('reply_message_id'))->body);
    }

    private function structuredPayload(Conversation $conversation, ConversationMessage $message, int $version): array
    {
        return [
            'schema_version' => 1,
            'event_id' => 'evt-shadow-'.$message->id,
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'execution_id' => 'exec-shadow-1',
            'expected_context_version' => $version,
            'interpretation' => [
                'schema_version' => 1,
                'intent' => 'continuation',
                'source' => 'rules',
                'confidence' => 0.9,
                'entities' => [
                    'service_query' => null,
                    'professional_query' => null,
                    'professional_preference' => 'unspecified',
                    'date' => '2026-12-01',
                    'date_expression' => 'amanhã',
                    'date_reason' => 'relative',
                    'period' => 'afternoon',
                    'clear_period' => false,
                    'time' => null,
                    'time_relation' => null,
                    'option_index' => null,
                ],
                'confirmation_candidate' => false,
                'requires_clarification' => false,
                'ambiguities' => [],
                'reference_date' => '2026-11-30',
                'timezone' => 'America/Sao_Paulo',
            ],
        ];
    }

    private function step(Conversation $conversation, IntegrationApplication $app, string $body)
    {
        $message = $this->incoming($conversation, $body);

        return $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id,
        ], $this->headers($app))->assertOk();
    }

    private function incoming(Conversation $conversation, string $body): ConversationMessage
    {
        return ConversationMessage::create(['organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id, 'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'department_id' => $conversation->current_department_id, 'direction' => 'inbound',
            'sender_type' => 'contact', 'message_type' => 'text', 'status' => 'received',
            'contact_phone' => '5517997461609', 'body' => $body]);
    }

    private function stepInteractive(
        Conversation $conversation,
        IntegrationApplication $app,
        string $replyId,
        string $title,
    ) {
        $message = $this->incoming($conversation, $title);
        $message->forceFill(['payload' => ['interactive_reply' => ['id' => $replyId, 'title' => $title]]])->save();

        return $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id, 'message_id' => $message->id,
        ], $this->headers($app))->assertOk();
    }

    private function stepWithInterpretation(
        Conversation $conversation,
        IntegrationApplication $app,
        string $body,
        array $interpretation,
    ) {
        $message = $this->incoming($conversation, $body);
        $eventId = 'structured-turn-'.$message->id;

        return $this->postJson('/api/v1/integrations/guided-scheduling/events', [
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'event_id' => $eventId,
            'organization_id' => $conversation->organization_id,
            'interpretation' => $interpretation,
        ], $this->headers($app) + ['Idempotency-Key' => $eventId]);
    }

    public function test_shared_gateway_binds_grant_to_event_and_tenant_and_preserves_shadow(): void
    {
        [$organization, $conversation, $application] = $this->fixture();
        $message = $this->incoming($conversation, 'agendar');
        $url = 'https://n8n.example.test/webhook/shared';
        $bearer = str_repeat('g', 64);
        $secret = str_repeat('h', 64);
        config([
            'event_engine.webhook_hosts' => ['n8n.example.test'],
            'event_engine.shared_guided_webhook_url' => $url,
            'event_engine.shared_guided_bearer_hash' => hash('sha256', $bearer),
        ]);
        $organization->update(['settings' => array_merge($organization->settings, [
            'shared_guided_scheduling' => ['application_id' => $application->id, 'mode' => 'shadow'],
        ])]);
        $hook = AutomationWebhook::create([
            'organization_id' => $organization->id, 'event_name' => 'message.received',
            'webhook_url' => $url, 'secret' => $secret, 'is_active' => true,
            'environment' => 'production', 'release_status' => 'production',
        ]);
        $event = DomainEvent::create([
            'event_id' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'conversation_id' => $conversation->id, 'type' => 'message.received',
            'deduplication_key' => 'shared-test-'.$message->id, 'payload' => ['message_id' => $message->id],
            'status' => 'completed',
        ]);
        EventDelivery::create(['domain_event_id' => $event->id, 'automation_webhook_id' => $hook->id]);
        $raw = json_encode(app(EventEnvelopeFactory::class)->make($event), JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $payload = ['raw_body' => $raw, 'event_id' => $event->event_id, 'timestamp' => $timestamp,
            'signature' => hash_hmac('sha256', $timestamp.'.'.$raw, $secret), 'signature_version' => 'v1'];
        $headers = ['Authorization' => 'Bearer '.$bearer];
        $prefix = '/api/v1/automation/shared-guided';
        $this->postJson($prefix.'/resolve', $payload)->assertUnauthorized();
        $this->postJson($prefix.'/resolve', array_replace($payload, ['signature' => str_repeat('0', 64)]), $headers)->assertForbidden();
        $grant = $this->postJson($prefix.'/resolve', $payload, $headers)->assertOk()
            ->assertJsonPath('operational', false)->json('grant');
        $headers += ['X-FeliTalk-Event-Grant' => $grant, 'Idempotency-Key' => $event->event_id];
        $this->getJson($prefix.'/conversations/'.$conversation->id.'/context', $headers)
            ->assertOk()->assertJsonPath('organization_id', $organization->id);
        $this->getJson($prefix.'/conversations/'.($conversation->id + 100).'/context', $headers)->assertForbidden();
        $this->postJson($prefix.'/events', [
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'message_id' => $message->id, 'event_id' => $event->event_id, 'expected_context_version' => 0,
        ], $headers)->assertForbidden();
        $organization->update(['settings' => array_merge($organization->settings, [
            'shared_guided_scheduling' => ['application_id' => $application->id, 'mode' => 'operational'],
        ])]);
        $hook->update(['last_test_status' => 'success']);
        $this->postJson($prefix.'/events', [
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'message_id' => $message->id, 'event_id' => $event->event_id, 'expected_context_version' => 0,
        ], $headers)->assertForbidden();
        [$second, $secondConversation, $secondApplication] = $this->fixture('-second');
        $secondMessage = $this->incoming($secondConversation, 'agendar');
        $second->update(['settings' => array_merge($second->settings, [
            'shared_guided_scheduling' => ['application_id' => $secondApplication->id, 'mode' => 'shadow'],
        ])]);
        $secondSecret = str_repeat('i', 64);
        $secondHook = AutomationWebhook::create([
            'organization_id' => $second->id, 'event_name' => 'message.received',
            'webhook_url' => $url, 'secret' => $secondSecret, 'is_active' => true,
            'environment' => 'testing', 'release_status' => 'homologation',
        ]);
        $secondEvent = DomainEvent::create([
            'event_id' => (string) Str::uuid(), 'organization_id' => $second->id,
            'conversation_id' => $secondConversation->id, 'type' => 'message.received',
            'deduplication_key' => 'shared-test-'.$secondMessage->id, 'payload' => ['message_id' => $secondMessage->id],
            'status' => 'completed',
        ]);
        EventDelivery::create(['domain_event_id' => $secondEvent->id, 'automation_webhook_id' => $secondHook->id]);
        $secondRaw = json_encode(app(EventEnvelopeFactory::class)->make($secondEvent), JSON_THROW_ON_ERROR);
        $secondPayload = ['raw_body' => $secondRaw, 'event_id' => $secondEvent->event_id, 'timestamp' => $timestamp,
            'signature' => hash_hmac('sha256', $timestamp.'.'.$secondRaw, $secondSecret), 'signature_version' => 'v1'];
        $central = ['Authorization' => 'Bearer '.$bearer];
        $this->postJson($prefix.'/resolve', array_replace($secondPayload, [
            'signature' => hash_hmac('sha256', $timestamp.'.'.$secondRaw, $secret),
        ]), $central)->assertForbidden();
        $secondGrant = $this->postJson($prefix.'/resolve', $secondPayload, $central)->assertOk()->json('grant');
        $this->getJson($prefix.'/conversations/'.$secondConversation->id.'/context', $central + [
            'X-FeliTalk-Event-Grant' => $secondGrant,
        ])->assertOk()->assertJsonPath('organization_id', $second->id);
        $this->getJson($prefix.'/conversations/'.$secondConversation->id.'/context', $headers)->assertForbidden();
        $this->getJson($prefix.'/conversations/'.$conversation->id.'/context', $central + [
            'X-FeliTalk-Event-Grant' => $secondGrant,
        ])->assertForbidden();

        $secondMessage->update(['message_type' => 'image']);
        $imageRaw = json_encode(app(EventEnvelopeFactory::class)->make($secondEvent), JSON_THROW_ON_ERROR);
        $this->postJson($prefix.'/resolve', array_replace($secondPayload, [
            'raw_body' => $imageRaw,
            'signature' => hash_hmac('sha256', $timestamp.'.'.$imageRaw, $secondSecret),
        ]), $central)->assertOk()->assertJsonPath('ignored', true)->assertJsonMissingPath('grant');
        $hook->update(['is_active' => false]);
        $this->getJson($prefix.'/conversations/'.$conversation->id.'/context', $headers)->assertForbidden();
        Http::assertNothingSent();
    }

    private function fixture(string $suffix = ''): array
    {
        $organization = Organization::create([
            'name' => 'Piloto'.$suffix,
            'is_active' => true,
            'plan' => 'pro',
            'settings' => [
                'automation_engine' => 'external',
                'feature_entitlements' => [
                    'attendance' => true,
                    'scheduling.enabled' => true,
                    'automation' => true,
                ],
            ],
        ]);
        config(['guided_scheduling.pilot_organization_id' => $organization->id]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'atendimento', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Canal',
            'provider' => 'evolution_go', 'instance_key' => 'pilot'.$suffix, 'base_url' => 'https://example.test',
            'api_key' => 'test', 'settings' => ['interactive_buttons_enabled' => false],
            'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Cliente',
            'phone' => '5517997461609', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id, 'contact_id' => $contact->id,
            'current_department_id' => $department->id, 'status' => 'waiting', 'origin' => 'whatsapp']);
        $app = IntegrationApplication::create(['organization_id' => $organization->id, 'name' => 'n8n',
            'client_id' => 'pilot'.$suffix, 'secret_hash' => hash('sha256', 'test-secret'),
            'allowed_origins' => [],
            'permissions' => ['messages:send'], 'is_active' => true]);

        return [$organization, $conversation, $app];
    }

    private function headers(IntegrationApplication $app): array
    {
        return ['X-Client-Id' => $app->client_id, 'Authorization' => 'Bearer test-secret'];
    }
}
