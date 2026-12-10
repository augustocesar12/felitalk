<?php

namespace Tests\Feature;

use App\Http\Controllers\GuidedGroupBookingController;
use App\Jobs\ConfirmGuidedGroupBooking;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\ExternalReference;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Scheduling\GuidedGroupCustomerFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SprintGroupReleaseIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_releases_offer_and_customer_confirms_group_through_canonical_event(): void
    {
        if (class_exists(GuidedGroupCustomerFlow::class) === false || class_exists(GuidedGroupBookingController::class) === false) {
            $this->markTestSkipped('Requires both sprint scheduling candidates; integrated workflow composes them.');
        }
        Queue::fake();
        Http::preventStrayRequests();
        config(['scheduling.base_url' => 'https://erpro.example.test', 'event_engine.erpro_saas_client_id' => 'test-client',
            'event_engine.erpro_saas_client_secret' => 'test-secret']);
        $organization = Organization::create(['name' => 'Piloto sintético', 'timezone' => 'America/Sao_Paulo', 'is_active' => true, 'plan' => 'pro',
            'licensing_external_id' => (string) Str::uuid(), 'settings' => ['automation_engine' => 'external',
                'feature_entitlements' => ['attendance' => true, 'scheduling.enabled' => true, 'automation' => true],
                'services_automation' => ['group_intake_enabled' => true, 'group_beneficiary_names_enabled' => true,
                    'group_booking_enabled' => true, 'group_customer_confirmation_enabled' => true]]]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento', 'is_default' => true, 'is_active' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'WhatsApp', 'provider' => 'evolution_go',
            'instance_key' => 'sprint-test', 'base_url' => 'https://evolution.example.test', 'api_key' => 'synthetic', 'status' => 'connected', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Cliente sintético', 'phone' => '5511999999999', 'is_active' => true]);
        $user = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $date = now('America/Sao_Paulo')->addDay()->format('Y-m-d');
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id, 'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id, 'status' => 'open', 'origin' => 'whatsapp', 'assigned_user_id' => $user->id,
            'requires_human' => true, 'bot_enabled' => false, 'metadata' => ['guided_scheduling' => ['version' => 7, 'stage' => 'group_intake', 'handoff' => true,
                'updated_at' => now()->toISOString(), 'group' => ['status' => 'awaiting_human', 'time_relationship' => 'consecutive', 'requests' => [
                    ['id' => '42-1', 'beneficiary' => ['type' => 'self', 'label' => 'você'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']],
                        'identity' => ['status' => 'operator_verified', 'customer_id' => '501']],
                    ['id' => '42-2', 'beneficiary' => ['type' => 'third_party', 'label' => 'seu pai'], 'date' => $date, 'services' => [['id' => 10, 'name' => 'Corte']],
                        'identity' => ['status' => 'operator_verified', 'customer_id' => '502']],
                ]]]]]);
        ExternalReference::create(['organization_id' => $organization->id, 'entity_type' => Contact::class, 'entity_id' => $contact->id,
            'system' => 'erpro', 'resource_type' => 'customer', 'external_id' => '501']);
        $integration = IntegrationApplication::create(['organization_id' => $organization->id, 'name' => 'n8n', 'client_id' => 'sprint-test',
            'secret_hash' => hash('sha256', 'test-secret'), 'allowed_origins' => [], 'permissions' => ['messages:send'], 'is_active' => true]);
        $calls = 0;
        Http::fake(function ($request) use ($date, &$calls) {
            $path = parse_url($request->url(), PHP_URL_PATH);

            return match (true) {
                str_ends_with($path, '/professionals') => Http::response(['data' => [['id' => '20', 'name' => 'Profissional']]]),
                str_ends_with($path, '/availability') => Http::response(['data' => [
                    ['starts_at' => $date.'T09:00:00-03:00'], ['starts_at' => $date.'T09:30:00-03:00'],
                ], 'quote' => ['duration_minutes' => 30, 'price' => '50.00']]),
                str_ends_with($path, '/appointment-groups') => (function () use ($date, &$calls) {
                    $calls += 1;

                    return Http::response(['data' => [
                        ['id' => '900', 'customer_id' => '501', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:00:00-03:00', 'status' => 'confirmado'],
                        ['id' => '901', 'customer_id' => '502', 'service' => ['id' => '10'], 'professional' => ['id' => '20'], 'starts_at' => $date.'T09:30:00-03:00', 'status' => 'confirmado'],
                    ]], 201);
                })(),
                str_contains($path, '/message/sendText/') => Http::response(['key' => ['id' => (string) Str::uuid()]]),
                default => Http::response([], 404),
            };
        });
        $plan = $this->actingAs($user)->postJson(route('conversations.scheduling.group-booking.plan', $conversation),
            ['expected_version' => 7, 'relationship' => 'consecutive'])->assertOk()->assertJsonCount(1, 'data.planning.offers');
        $offer = $plan->json('data.planning.offers.0.id');
        $this->actingAs($user)->postJson(route('conversations.scheduling.group-booking.release', $conversation),
            ['expected_version' => 8, 'offer_id' => $offer, 'identity_authorized' => true])->assertOk()->assertJsonPath('data.status', 'customer_offer');
        $state = data_get($conversation->fresh()->metadata, 'guided_scheduling');
        $this->assertSame('customer_offer', $state['group']['status']);
        $this->assertNull($conversation->fresh()->assigned_user_id);
        $this->assertSame(0, $calls);
        $message = ConversationMessage::create(['organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id, 'department_id' => $department->id, 'direction' => 'inbound', 'sender_type' => 'contact',
            'message_type' => 'text', 'status' => 'received', 'contact_phone' => $contact->phone,
            'body' => 'CONFIRMAR GRUPO '.$state['group']['customer_offer']['code']]);
        $this->postJson('/api/v1/integrations/guided-scheduling/events', ['conversation_id' => $conversation->id, 'message_id' => $message->id],
            ['X-Client-Id' => $integration->client_id, 'Authorization' => 'Bearer test-secret'])->assertOk();
        $attempt = data_get($conversation->fresh()->metadata, 'guided_scheduling.group.booking_attempt');
        $this->assertSame('booking_pending', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->assertSame(0, $calls);
        $job = new ConfirmGuidedGroupBooking($organization->id, $conversation->id, $attempt['key']);
        app()->call([$job, 'handle']);
        $this->assertSame('confirmed', data_get($conversation->fresh()->metadata, 'guided_scheduling.group.status'));
        $this->assertSame(1, $calls);
        app()->call([$job, 'handle']);
        $this->assertSame(1, $calls);
    }
}
