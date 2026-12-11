<?php

namespace Tests\Feature;

use App\Jobs\ProcessConversationAudioTranscription;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Mobile\ErproMobileIdentityProvisioner;
use App\Services\Mobile\MobileAccessPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobilePilotApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_infinitepay_cannot_be_sent_through_mobile_message_api(): void
    {
        $pilot = Organization::create(['name' => 'Sintética', 'is_active' => true, 'plan' => 'pro']);
        config(['mobile.pilot_organization_ids' => [$pilot->id], 'mobile.infinitepay_new_operations_enabled' => false]);
        $admin = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $conversation = $this->conversation($pilot, 'Cliente sintético');
        $before = ConversationMessage::count();
        Http::preventStrayRequests();
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('mobile', ['mobile'])->plainTextToken];
        $this->postJson('/api/v1/mobile/conversations/'.$conversation->id.'/messages', ['body' => 'Pague em https://checkout.infinitepay.io/synthetic'], $headers)->assertForbidden();
        $this->assertDatabaseCount('conversation_messages', $before);
        Http::assertNothingSent();
    }

    public function test_mobile_push_registration_is_authenticated_and_removed_on_logout(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $user = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];
        $installation = (string) Str::uuid();
        $payload = ['installation' => $installation, 'token' => 'synthetic-fcm-token'];
        $this->postJson('/api/v1/mobile/push-devices', $payload)->assertUnauthorized();
        $this->postJson('/api/v1/mobile/push-devices', $payload, $headers)->assertOk();
        $this->postJson('/api/v1/mobile/push-devices', $payload, $headers)->assertOk();
        $this->assertDatabaseCount('mobile_push_devices', 1);
        $this->assertDatabaseHas('mobile_push_devices', ['organization_id' => $pilot->id, 'user_id' => $user->id,
            'installation' => $installation, 'token_hash' => hash('sha256', 'synthetic-fcm-token')]);
        $this->postJson('/api/v1/mobile/logout', [], $headers)->assertOk();
        $this->assertDatabaseCount('mobile_push_devices', 0);
    }

    public function test_mobile_searches_visible_conversations_and_filters_closed_status(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $admin = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $mariana = $this->conversation($pilot, 'Mariana Souza');
        $foreign = $this->conversation($other, 'Mariana de outro tenant');
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/conversations?q=Mariana', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mariana->id);
        $this->getJson('/api/v1/mobile/conversations?q='.$foreign->contact->phone, $headers)
            ->assertOk()->assertJsonCount(0, 'data');
        $mariana->forceFill(['status' => 'closed'])->save();
        $this->getJson('/api/v1/mobile/conversations?status=open&q=Mariana', $headers)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/mobile/conversations?status=closed&q=Mariana', $headers)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mariana->id);
    }

    public function test_mobile_finds_only_visible_conversations_by_customer_phone(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $admin = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente correto');
        $foreign = $this->conversation($other, 'Outro tenant');
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/conversations?phone=5511999990001', $headers)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id)
            ->assertJsonPath('data.0.phone', $own->contact->phone)
            ->assertJsonPath('data.0.can_reply', true);
        $this->getJson('/api/v1/mobile/conversations?phone='.$foreign->contact->phone, $headers)
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/mobile/conversations?phone=123', $headers)
            ->assertStatus(422);
    }

    public function test_mobile_can_close_only_a_visible_conversation_with_web_closure_rules(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $admin = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente piloto');
        $foreign = $this->conversation($other, 'Cliente estrangeiro');
        $headers = ['Authorization' => 'Bearer '.$admin->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/conversations', $headers)
            ->assertOk()->assertJsonPath('data.0.can_close', true);
        $this->postJson("/api/v1/mobile/conversations/{$foreign->id}/close", [], $headers)
            ->assertForbidden();
        $this->postJson("/api/v1/mobile/conversations/{$own->id}/close", [], $headers)
            ->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame('closed', $own->fresh()->status);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $own->id, 'event_type' => 'conversation.closed',
        ]);
        $this->getJson('/api/v1/mobile/conversations', $headers)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/v1/mobile/conversations/{$own->id}/close", [], $headers)
            ->assertForbidden();
    }

    public function test_mobile_history_starts_with_latest_page_and_loads_older_without_overlap(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $user = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $conversation = $this->conversation($pilot, 'Cliente piloto');
        $original = ConversationMessage::where('conversation_id', $conversation->id)->firstOrFail();
        for ($i = 2; $i <= 65; $i++) {
            ConversationMessage::create([
                'organization_id' => $pilot->id, 'conversation_id' => $conversation->id,
                'department_id' => $original->department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'direction' => 'inbound', 'sender_type' => 'contact',
                'body' => "Mensagem {$i}", 'status' => 'received',
            ]);
        }
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];
        $path = "/api/v1/mobile/conversations/{$conversation->id}/messages";
        $latest = $this->getJson($path, $headers)->assertOk()
            ->assertJsonCount(50, 'data')->assertJsonPath('has_more', true)
            ->assertJsonPath('data.49.body', 'Mensagem 65');
        $before = $latest->json('next_before_id');
        $older = $this->getJson("{$path}?before_id={$before}", $headers)->assertOk()
            ->assertJsonCount(15, 'data')->assertJsonPath('has_more', false)
            ->assertJsonPath('next_before_id', null);
        $this->assertLessThan($before, $older->json('data.14.id'));
    }

    public function test_mobile_audio_transcription_is_queued_once_and_requires_licensed_visible_audio(): void
    {
        Queue::fake();
        config()->set('services.openai.transcription_enabled', true);
        config()->set('services.openai.api_key', 'test-key');
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'plan' => Organization::PLAN_PRO]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $user = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente piloto');
        $foreign = $this->conversation($other, 'Outro cliente');
        $message = ConversationMessage::where('conversation_id', $own->id)->firstOrFail();
        $attachment = ConversationAttachment::create([
            'organization_id' => $pilot->id, 'conversation_id' => $own->id,
            'conversation_message_id' => $message->id, 'department_id' => $message->department_id,
            'whatsapp_instance_id' => $own->whatsapp_instance_id, 'direction' => 'inbound',
            'media_type' => 'audio', 'mime_type' => 'audio/ogg', 'file_size' => 10,
            'storage_disk' => 'local', 'storage_path' => 'mobile/media/teste.ogg',
            'stored_name' => 'teste.ogg', 'display_name' => 'teste.ogg',
        ]);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson("/api/v1/mobile/conversations/{$own->id}/messages", $headers)
            ->assertOk()->assertJsonPath('data.0.attachments.0.can_transcribe', true);
        $path = "/api/v1/mobile/conversations/{$own->id}/attachments/{$attachment->id}/transcription";
        $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('status', 'pending');
        Queue::assertPushed(ProcessConversationAudioTranscription::class, 1);
        $this->postJson("/api/v1/mobile/conversations/{$foreign->id}/attachments/{$attachment->id}/transcription", [], $headers)
            ->assertForbidden();
    }

    public function test_mobile_messages_expose_licensed_media_and_transcript_with_tenant_guard(): void
    {
        Storage::fake('local');
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'plan' => Organization::PLAN_PRO]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $user = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente piloto');
        $foreign = $this->conversation($other, 'Outro cliente');
        $message = ConversationMessage::where('conversation_id', $own->id)->firstOrFail();
        Storage::disk('local')->put('mobile/media/teste.ogg', 'audio-test');
        $attachment = ConversationAttachment::create([
            'organization_id' => $pilot->id, 'conversation_id' => $own->id,
            'conversation_message_id' => $message->id, 'department_id' => $message->department_id,
            'whatsapp_instance_id' => $own->whatsapp_instance_id, 'direction' => 'inbound',
            'media_type' => 'audio', 'mime_type' => 'audio/ogg', 'file_size' => 10,
            'storage_disk' => 'local', 'storage_path' => 'mobile/media/teste.ogg',
            'stored_name' => 'teste.ogg', 'display_name' => 'teste.ogg',
        ]);
        ConversationAttachmentTranscription::create([
            'organization_id' => $pilot->id, 'conversation_id' => $own->id,
            'conversation_message_id' => $message->id, 'conversation_attachment_id' => $attachment->id,
            'provider' => 'test', 'model' => 'test', 'status' => 'completed',
            'transcript' => 'Quero agendar amanhã.',
        ]);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson("/api/v1/mobile/conversations/{$own->id}/messages", $headers)
            ->assertOk()->assertJsonPath('data.0.attachments.0.name', 'teste.ogg')
            ->assertJsonPath('data.0.attachments.0.transcript', 'Quero agendar amanhã.');
        $this->get("/api/v1/mobile/conversations/{$own->id}/attachments/{$attachment->id}", $headers)
            ->assertOk()->assertHeader('Content-Type', 'audio/ogg');
        $this->get("/api/v1/mobile/conversations/{$foreign->id}/attachments/{$attachment->id}", $headers)
            ->assertNotFound();
    }

    public function test_pilot_login_lists_only_own_tenant_and_rejects_foreign_history(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $user = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente piloto');
        $foreign = $this->conversation($other, 'Cliente estrangeiro');

        $token = $this->postJson('/api/v1/mobile/login', [
            'email' => $user->email, 'password' => 'password', 'device_name' => 'Teste',
        ])->assertOk()->json('token');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/mobile/conversations', $headers)
            ->assertOk()->assertJsonPath('data.0.id', $own->id)->assertJsonMissing(['id' => $foreign->id]);
        $this->getJson("/api/v1/mobile/conversations/{$foreign->id}/messages", $headers)->assertForbidden();
        $this->getJson("/api/v1/mobile/conversations/{$own->id}/messages", $headers)
            ->assertOk()->assertJsonPath('data.0.body', 'Mensagem piloto');

        $this->postJson('/api/v1/mobile/logout', [], $headers)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/mobile/conversations', $headers)->assertUnauthorized();
    }

    public function test_commercial_access_is_not_restricted_to_pilot_ids_and_inactive_user_cannot_login(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $outside = User::factory()->create(['organization_id' => $other->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $inactive = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => false]);

        $this->postJson('/api/v1/mobile/login', [
            'email' => $outside->email, 'password' => 'password', 'device_name' => 'Teste',
        ])->assertOk()->assertJsonPath('user.organization.id', $other->id)
            ->assertJsonPath('user.capabilities.attendance', true);
        $this->postJson('/api/v1/mobile/login', [
            'email' => $inactive->email, 'password' => 'password', 'device_name' => 'Teste',
        ])->assertUnprocessable();
    }

    public function test_explicit_mobile_denial_does_not_revoke_attendance_and_legacy_absence_is_compatible(): void
    {
        $organization = Organization::create([
            'name' => 'Empresa sintética', 'is_active' => true, 'licensing_status' => 'licensed',
            'provisioning_status' => 'provisioned', 'licensing_external_id' => (string) Str::uuid(),
        ]);
        $snapshot = [
            'schema_version' => 2, 'valid' => true, 'status' => 'licensed',
            'commercial_contract' => ['entitlements' => ['attendance' => true, 'automation' => true, 'scheduling.enabled' => false]],
        ];
        $license = OrganizationLicense::create([
            'organization_id' => $organization->id, 'erpro_tenant_id' => $organization->licensing_external_id,
            'credentials' => [], 'checked_at' => now(), 'last_validated_at' => now(),
            'valid_until' => now()->addDay(), 'snapshot' => $snapshot,
        ]);
        $policy = app(MobileAccessPolicy::class);
        $this->assertTrue($policy->allowsOrganization($organization->fresh()));
        $snapshot['commercial_contract']['entitlements']['mobile.access'] = false;
        $license->update(['snapshot' => $snapshot]);
        $this->assertFalse($policy->allowsOrganization($organization->fresh()));
        $this->assertTrue($organization->fresh()->hasFeature('attendance'));
        $snapshot['commercial_contract']['entitlements']['mobile.access'] = true;
        $license->update(['snapshot' => $snapshot]);
        $this->assertTrue($policy->allowsOrganization($organization->fresh()));
        $this->assertFalse($organization->fresh()->hasFeature('scheduling.enabled'));
    }

    public function test_licensed_company_without_attendance_entitlement_cannot_use_mobile(): void
    {
        $organization = Organization::create([
            'name' => 'Sem atendimento', 'is_active' => true, 'licensing_status' => 'licensed',
            'provisioning_status' => 'provisioned', 'licensing_external_id' => (string) Str::uuid(),
        ]);
        OrganizationLicense::create([
            'organization_id' => $organization->id,
            'erpro_tenant_id' => $organization->licensing_external_id,
            'credentials' => [],
            'checked_at' => now(),
            'last_validated_at' => now(),
            'valid_until' => now()->addDay(),
            'snapshot' => [
                'schema_version' => 2,
                'valid' => true,
                'status' => 'licensed',
                'commercial_contract' => ['entitlements' => ['attendance' => false]],
            ],
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);

        $this->postJson('/api/v1/mobile/login', [
            'email' => $user->email, 'password' => 'password', 'device_name' => 'Teste',
        ])->assertUnprocessable();
    }

    public function test_mobile_user_can_claim_available_conversation_and_stale_competitor_is_rejected(): void
    {
        $organization = Organization::create(['name' => 'Comercial', 'is_active' => true]);
        $owner = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $competitor = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $conversation = $this->conversation($organization, 'Cliente disponível');
        $ownerHeaders = ['Authorization' => 'Bearer '.$owner->createToken('mobile', ['mobile'])->plainTextToken];
        $competitorHeaders = ['Authorization' => 'Bearer '.$competitor->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/conversations', $ownerHeaders)
            ->assertOk()->assertJsonPath('data.0.can_claim', true);
        $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/claim", [], $ownerHeaders)
            ->assertOk()
            ->assertJsonPath('assigned_user_id', $owner->id)
            ->assertJsonPath('automation.paused', true)
            ->assertJsonPath('automation.enabled', false);
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/claim", [], $competitorHeaders)
            ->assertConflict();
        $this->assertDatabaseHas('conversation_events', [
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.assigned',
            'user_id' => $owner->id,
        ]);
    }

    public function test_mobile_user_can_continue_or_restart_automation_and_reopen_closed_conversation(): void
    {
        $organization = Organization::create([
            'name' => 'Comercial automatizada',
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
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $conversation = $this->conversation($organization, 'Cliente automação');
        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
            'requires_human' => true,
            'bot_enabled' => false,
            'metadata' => ['guided_scheduling' => [
                'stage' => 'date',
                'version' => 3,
                'generation' => 1,
                'handoff' => false,
                'updated_at' => now()->toISOString(),
            ]],
        ])->save();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $resume = $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/automation/resume", [
            'expected_version' => 3,
            'mode' => 'continue',
        ], $headers);
        $this->assertSame(200, $resume->status(), json_encode($resume->json()));
        $resume
            ->assertJsonPath('status', 'automation_resumed')
            ->assertJsonPath('mode', 'continue')
            ->assertJsonPath('automation.version', 4)
            ->assertJsonPath('automation.paused', false)
            ->assertJsonPath('automation.enabled', true);
        $this->assertSame('date', data_get($conversation->fresh()->metadata, 'guided_scheduling.stage'));

        $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/automation/resume", [
            'expected_version' => 3,
            'mode' => 'continue',
        ], $headers)->assertConflict();

        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
            'requires_human' => true,
            'bot_enabled' => false,
            'metadata' => ['guided_scheduling' => [
                'stage' => 'resume',
                'version' => 4,
                'generation' => 2,
                'handoff' => true,
                'updated_at' => now()->toISOString(),
            ]],
        ])->save();
        $afterHandoff = $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/automation/resume", [
            'expected_version' => 4,
            'mode' => 'continue',
        ], $headers);
        $this->assertSame(200, $afterHandoff->status(), json_encode($afterHandoff->json()));
        $afterHandoff
            ->assertJsonPath('status', 'automation_resumed')
            ->assertJsonPath('mode', 'restart')
            ->assertJsonPath('automation.version', 5)
            ->assertJsonPath('automation.paused', false)
            ->assertJsonPath('automation.enabled', true);
        $conversation->refresh();
        $this->assertSame('idle', data_get($conversation->metadata, 'guided_scheduling.stage'));
        $this->assertFalse((bool) data_get($conversation->metadata, 'guided_scheduling.handoff'));
        $this->assertFalse($conversation->requires_human);
        $this->assertTrue($conversation->bot_enabled);
        $this->assertNull($conversation->assigned_user_id);

        $conversation->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $user->id])->save();
        $automatic = $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/reopen", [
            'mode' => 'automatic',
            'expected_version' => 5,
        ], $headers);
        $this->assertSame(200, $automatic->status(), 'automatic: '.json_encode($automatic->json()));
        $automatic
            ->assertJsonPath('status', 'reopened')
            ->assertJsonPath('mode', 'automatic')
            ->assertJsonPath('automation.version', 6)
            ->assertJsonPath('automation.paused', false);
        $this->assertSame('idle', data_get($conversation->fresh()->metadata, 'guided_scheduling.stage'));

        $humanContact = Contact::create([
            'organization_id' => $organization->id,
            'name' => 'Cliente humano',
            'phone' => '551188880001',
        ]);
        $humanConversation = Conversation::create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'contact_id' => $humanContact->id,
            'current_department_id' => $conversation->current_department_id,
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => $user->id,
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'origin' => 'whatsapp',
            'metadata' => ['guided_scheduling' => [
                'stage' => 'idle',
                'version' => 5,
                'generation' => 2,
                'handoff' => false,
            ]],
        ]);
        $this->app['auth']->forgetGuards();
        $human = $this->postJson("/api/v1/mobile/conversations/{$humanConversation->id}/reopen", [
            'mode' => 'human',
            'expected_version' => 5,
        ], $headers);
        $this->assertSame(200, $human->status(), 'human: '.json_encode($human->json()));
        $human
            ->assertJsonPath('mode', 'human')
            ->assertJsonPath('assigned_user_id', $user->id)
            ->assertJsonPath('automation.paused', true)
            ->assertJsonPath('automation.enabled', false);
    }

    public function test_web_user_can_resume_and_reopen_automation_using_the_canonical_operations(): void
    {
        $organization = Organization::create([
            'name' => 'Comercial web automatizada',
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
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);
        $conversation = $this->conversation($organization, 'Cliente web');
        $conversation->forceFill([
            'assigned_user_id' => $user->id,
            'assigned_at' => now(),
            'status' => 'open',
            'requires_human' => true,
            'bot_enabled' => false,
            'metadata' => ['guided_scheduling' => [
                'stage' => 'date',
                'version' => 8,
                'generation' => 3,
                'handoff' => false,
                'updated_at' => now()->toISOString(),
            ]],
        ])->save();

        $this->actingAs($user)
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Continuar automacao')
            ->assertSee('Reiniciar automacao');

        $this->actingAs($user)
            ->post(route('conversations.automation.resume', $conversation), [
                'expected_version' => 8,
                'mode' => 'continue',
            ])
            ->assertRedirect(route('conversations.show', $conversation))
            ->assertSessionHas('success');

        $conversation->refresh();
        $this->assertFalse($conversation->requires_human);
        $this->assertTrue($conversation->bot_enabled);
        $this->assertSame(9, data_get($conversation->metadata, 'guided_scheduling.version'));

        $conversation->forceFill([
            'status' => 'closed',
            'closed_at' => now(),
            'closed_by' => $user->id,
        ])->save();

        $this->actingAs($user)
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Reabrir com automacao');

        $this->actingAs($user)
            ->post(route('conversations.automation.reopen', $conversation), [
                'mode' => 'automatic',
                'expected_version' => 9,
            ])
            ->assertRedirect(route('conversations.show', $conversation))
            ->assertSessionHas('success');

        $conversation->refresh();
        $this->assertSame('waiting', $conversation->status);
        $this->assertNull($conversation->assigned_user_id);
        $this->assertSame('idle', data_get($conversation->metadata, 'guided_scheduling.stage'));
        $this->assertSame(10, data_get($conversation->metadata, 'guided_scheduling.version'));
    }

    public function test_mobile_home_and_channel_inventory_are_tenant_scoped_and_do_not_expose_credentials(): void
    {
        $organization = Organization::create(['name' => 'Comercial', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outro tenant', 'is_active' => true]);
        $user = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $ownConversation = $this->conversation($organization, 'Cliente local');
        $ownConversation->forceFill(['unread_count' => 2])->save();
        $this->conversation($other, 'Cliente externo');
        WhatsappInstance::query()->where('organization_id', $organization->id)->firstOrFail()
            ->forceFill(['api_key' => 'segredo-local', 'status' => 'connected'])->save();
        WhatsappInstance::query()->where('organization_id', $other->id)->firstOrFail()
            ->forceFill(['api_key' => 'segredo-externo', 'status' => 'connected'])->save();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/home', $headers)
            ->assertOk()
            ->assertJsonPath('conversations.open', 1)
            ->assertJsonPath('conversations.unread', 1)
            ->assertJsonPath('whatsapp.connected_instances', 1)
            ->assertJsonPath('whatsapp.status', 'connected');
        $channels = $this->getJson('/api/v1/mobile/channels', $headers)
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.state', 'connected');
        $channels->assertJsonMissing(['api_key' => 'segredo-local'])
            ->assertJsonMissing(['api_key' => 'segredo-externo']);
    }

    public function test_mobile_channel_disconnect_is_tenant_scoped_and_does_not_fake_evolution_disconnect(): void
    {
        $organization = Organization::create(['name' => 'Comercial', 'is_active' => true]);
        $other = Organization::create(['name' => 'Outro tenant', 'is_active' => true]);
        $user = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $this->conversation($organization, 'Canal local');
        $this->conversation($other, 'Canal externo');
        $own = WhatsappInstance::query()->where('organization_id', $organization->id)->firstOrFail();
        $foreign = WhatsappInstance::query()->where('organization_id', $other->id)->firstOrFail();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $this->postJson("/api/v1/mobile/channels/{$foreign->id}/disconnect", [
            'confirmation' => 'disconnect',
        ], $headers)->assertNotFound();
        $this->postJson("/api/v1/mobile/channels/{$own->id}/disconnect", [
            'confirmation' => 'disconnect',
        ], $headers)->assertUnprocessable()->assertJsonPath('code', 'provider_disconnect_not_supported');

        $this->assertTrue($own->fresh()->is_active);
    }

    public function test_viewer_cannot_send_message_and_token_without_mobile_ability_is_blocked(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        $viewer = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        $conversation = $this->conversation($pilot, 'Cliente piloto');

        $wrongAbility = $viewer->createToken('wrong', ['other'])->plainTextToken;
        $this->getJson('/api/v1/mobile/conversations', ['Authorization' => 'Bearer '.$wrongAbility])->assertForbidden();
        $this->app['auth']->forgetGuards();

        $mobileToken = $viewer->createToken('mobile', ['mobile'])->plainTextToken;
        $this->postJson("/api/v1/mobile/conversations/{$conversation->id}/messages", ['body' => 'Nao enviar'], [
            'Authorization' => 'Bearer '.$mobileToken,
        ])->assertForbidden();
        $this->assertDatabaseMissing('conversation_messages', ['body' => 'Nao enviar']);
    }

    public function test_scheduling_uses_existing_server_side_erpro_client_and_tenant_guard(): void
    {
        $pilot = Organization::create([
            'name' => 'Piloto', 'is_active' => true, 'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]],
        ]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $user = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $own = $this->conversation($pilot, 'Cliente piloto');
        $foreign = $this->conversation($other, 'Cliente estrangeiro');
        Http::fake(['*/services' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]])]);
        $headers = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson("/api/v1/mobile/conversations/{$own->id}/scheduling/services", $headers)
            ->assertOk()->assertJsonPath('data.0.name', 'Corte');
        $this->getJson("/api/v1/mobile/conversations/{$foreign->id}/scheduling/services", $headers)->assertForbidden();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->hasHeader('X-ERPRO-TENANT-ID', $pilot->licensing_external_id)
            && $request->hasHeader('X-ERPRO-SIGNATURE'));
    }

    public function test_daily_agenda_is_tenant_scoped_and_requires_scheduling_access(): void
    {
        $pilot = Organization::create([
            'name' => 'Piloto', 'is_active' => true, 'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]],
        ]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $user = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $viewer = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        Http::fake(['*/appointments?date=*' => Http::response(['data' => [[
            'id' => '900', 'client_name' => 'Maria', 'starts_at_local' => '2026-11-17 09:30',
        ]], 'date' => '2026-11-17', 'timezone' => 'America/Sao_Paulo'])]);

        $adminHeaders = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];
        $viewerHeaders = ['Authorization' => 'Bearer '.$viewer->createToken('mobile', ['mobile'])->plainTextToken];
        $this->getJson('/api/v1/mobile/scheduling/appointments?date=2026-11-17', $adminHeaders)
            ->assertOk()->assertJsonPath('data.0.client_name', 'Maria');
        $this->getJson('/api/v1/mobile/scheduling/appointments?date=2026-11-17&include_cancelled=1', $adminHeaders)
            ->assertOk()->assertJsonPath('data.0.client_name', 'Maria');
        $this->getJson('/api/v1/mobile/scheduling/appointments?date=invalid', $adminHeaders)->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/mobile/scheduling/appointments?date=2026-11-17', $viewerHeaders)->assertForbidden();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->hasHeader('X-ERPRO-TENANT-ID', $pilot->licensing_external_id)
            && str_contains($request->url(), 'include_cancelled=1'));
    }

    public function test_standalone_booking_searches_customers_and_forwards_idempotency_and_server_actor(): void
    {
        $pilot = Organization::create([
            'name' => 'Piloto', 'is_active' => true, 'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]],
        ]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $admin = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $viewer = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        Http::fake([
            '*/services' => Http::response(['data' => [['id' => '1', 'name' => 'Corte']]]),
            '*/customers/search*' => Http::response(['data' => [['id' => '2', 'name' => 'Maria']]]),
            '*/appointments' => Http::response(['data' => ['id' => '3', 'customer_id' => null]], 201),
            '*/appointments/3/customer' => Http::response(['data' => ['id' => '3', 'customer_id' => '2', 'client_name' => 'Maria']]),
        ]);
        $adminHeaders = ['Authorization' => 'Bearer '.$admin->createToken('mobile', ['mobile'])->plainTextToken];
        $viewerHeaders = ['Authorization' => 'Bearer '.$viewer->createToken('mobile', ['mobile'])->plainTextToken];
        $this->getJson('/api/v1/mobile/scheduling/services', $adminHeaders)->assertOk()->assertJsonPath('data.0.name', 'Corte');
        $this->getJson('/api/v1/mobile/scheduling/customers/search?q=Maria', $adminHeaders)
            ->assertOk()->assertJsonPath('data.0.name', 'Maria');
        $payload = ['service_id' => 1, 'professional_id' => 4, 'starts_at' => '2026-11-17T09:30:00-03:00',
            'idempotency_key' => 'booking-test-123'];
        $this->postJson('/api/v1/mobile/scheduling/appointments', $payload, $adminHeaders)
            ->assertOk()->assertJsonPath('data.customer_id', null);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments')
            && $request->hasHeader('Idempotency-Key', 'booking-test-123')
            && $request['actor']['id'] === (string) $admin->id
            && isset($request['customer_id']) === false);
        $selected = array_replace($payload, ['customer_id' => 2, 'client_name' => 'Maria',
            'idempotency_key' => 'booking-test-456']);
        $this->postJson('/api/v1/mobile/scheduling/appointments', $selected, $adminHeaders)
            ->assertOk()->assertJsonPath('meta.customer_mismatch', true);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments')
            && $request->hasHeader('Idempotency-Key', 'booking-test-456')
            && $request['customer_id'] === 2
            && $request['client_name'] === 'Maria');
        $this->patchJson('/api/v1/mobile/scheduling/appointments/3/customer', ['customer_id' => 2], $adminHeaders)
            ->assertOk()->assertJsonPath('data.client_name', 'Maria');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments/3/customer')
            && $request['customer_id'] === 2 && $request['actor']['id'] === (string) $admin->id);
        $this->postJson('/api/v1/mobile/scheduling/appointments', array_diff_key($payload, ['idempotency_key' => true]), $adminHeaders)
            ->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/mobile/scheduling/appointments', $payload, $viewerHeaders)->assertForbidden();
        $this->patchJson('/api/v1/mobile/scheduling/appointments/3/customer', ['customer_id' => 2], $viewerHeaders)->assertForbidden();
    }

    public function test_mobile_agenda_status_uses_server_actor_and_rejects_viewer(): void
    {
        $pilot = Organization::create([
            'name' => 'Piloto', 'is_active' => true, 'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]],
        ]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $user = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        $viewer = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_VIEWER, 'is_active' => true]);
        Http::fake(['*/appointments/900/status' => Http::response(['data' => ['id' => '900', 'status' => 'atendido']])]);
        $adminHeaders = ['Authorization' => 'Bearer '.$user->createToken('mobile', ['mobile'])->plainTextToken];
        $viewerHeaders = ['Authorization' => 'Bearer '.$viewer->createToken('mobile', ['mobile'])->plainTextToken];

        $this->patchJson('/api/v1/mobile/scheduling/appointments/900/status', ['status' => 'atendido', 'actor' => ['id' => 'forged']], $adminHeaders)
            ->assertOk()->assertJsonPath('data.status', 'atendido');
        $this->patchJson('/api/v1/mobile/scheduling/appointments/900/status', ['status' => 'invalid'], $adminHeaders)->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->patchJson('/api/v1/mobile/scheduling/appointments/900/status', ['status' => 'confirmado'], $viewerHeaders)->assertForbidden();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['actor']['id'] === (string) $user->id
            && $request->hasHeader('X-ERPRO-TENANT-ID', $pilot->licensing_external_id));
    }

    public function test_service_management_and_financial_summary_require_manager_role_and_forward_actor(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $manager = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_MANAGER, 'is_active' => true]);
        $attendant = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ATTENDANT, 'is_active' => true]);
        Http::fake([
            '*/management/services*' => Http::response(['data' => [['id' => '10', 'name' => 'Corte']]]),
            '*/management/financial-summary*' => Http::response(['data' => ['attended' => 1]]),
        ]);
        $headers = ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken];
        $attendantHeaders = ['Authorization' => 'Bearer '.$attendant->createToken('mobile', ['mobile'])->plainTextToken];

        $this->getJson('/api/v1/mobile/scheduling/management/services', $headers)->assertOk();
        $this->postJson('/api/v1/mobile/scheduling/management/services', [
            'name' => 'Corte', 'duration_min' => 30, 'price' => 45,
            'actor_role' => 'admin',
        ], $headers)->assertCreated();
        $this->getJson('/api/v1/mobile/scheduling/management/financial-summary?start=2026-11-18&end=2026-11-18', $headers)
            ->assertOk()->assertJsonPath('data.attended', 1);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/management/financial-summary')
            && str_contains($request->url(), 'actor_role=manager')
            && str_contains($request->url(), 'actor_id='.$manager->id));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/management/services')
            && $request->method() === 'POST' && $request['actor_role'] === 'manager'
            && $request['actor_id'] === (string) $manager->id);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/mobile/scheduling/management/services', $attendantHeaders)->assertForbidden();
    }

    public function test_receipts_professionals_and_reminder_contracts_forward_only_server_actor(): void
    {
        $organization = Organization::create(['name' => 'Comercial', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $manager = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_MANAGER, 'is_active' => true,
        ]);
        $headers = ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken];
        Http::fake([
            '*/management/receipts*' => Http::response(['data' => [], 'summary' => ['received' => '0.00'], 'meta' => ['total' => 0]]),
            '*/management/professionals*' => Http::response(['data' => [['id' => '20', 'name' => 'Ana']]]),
            '*/management/reminder-settings*' => Http::response(['data' => ['d1_enabled' => true, 'd1_time' => '09:00']]),
        ]);

        $this->getJson('/api/v1/mobile/scheduling/management/receipts?start=2026-11-01&end=2026-11-30', $headers)
            ->assertOk()->assertJsonPath('summary.received', '0.00');
        $this->getJson('/api/v1/mobile/scheduling/management/professionals', $headers)
            ->assertOk()->assertJsonPath('data.0.name', 'Ana');
        $this->putJson('/api/v1/mobile/scheduling/management/professionals/20/schedules/1', [
            'start_time' => '08:00', 'end_time' => '18:00', 'slot_interval_min' => 30,
            'actor_id' => 'forged', 'actor_role' => 'admin',
        ], $headers)->assertOk();
        $this->patchJson('/api/v1/mobile/scheduling/management/reminder-settings', [
            'd1_enabled' => true, 'd1_time' => '09:00', 'same_day_enabled' => true,
            'same_day_lead_minutes' => 120, 'channel' => 'whatsapp',
            'actor_id' => 'forged', 'actor_role' => 'admin',
        ], $headers)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/management/receipts')
            && str_contains($request->url(), 'actor_id='.$manager->id)
            && str_contains($request->url(), 'actor_role=manager'));
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/management/professionals/20/schedules/1')
            && $request['actor_id'] === (string) $manager->id && $request['actor_role'] === 'manager');
        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && str_ends_with($request->url(), '/management/reminder-settings')
            && $request['actor_id'] === (string) $manager->id && $request['actor_role'] === 'manager');
    }

    public function test_manager_creates_professional_access_with_tenant_scoped_conversations(): void
    {
        $organization = Organization::create(['name' => 'Comercial', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        $other = Organization::create(['name' => 'Outra', 'is_active' => true]);
        config()->set('mobile.pilot_organization_ids', [$organization->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $manager = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_MANAGER, 'is_active' => true,
        ]);
        $commercial = Department::create(['organization_id' => $organization->id, 'name' => 'Comercial', 'slug' => 'comercial', 'is_active' => true]);
        $agenda = Department::create(['organization_id' => $organization->id, 'name' => 'Agenda', 'slug' => 'agenda', 'is_active' => true]);
        $foreign = Department::create(['organization_id' => $other->id, 'name' => 'Outro', 'slug' => 'outro', 'is_active' => true]);
        Http::fake([
            '*/management/professionals' => Http::response(['data' => [
                'id' => '55', 'name' => 'Ana Profissional',
                'access' => ['enabled' => true, 'invitation_status' => 'sent', 'user' => [
                    'id' => '901', 'name' => 'Ana Profissional',
                    'email' => 'ana@example.test', 'role' => 'attendant',
                ]],
            ]], 201),
        ]);
        $headers = ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken];

        $this->postJson('/api/v1/mobile/scheduling/management/professionals', [
            'name' => 'Ana Profissional',
            'email' => 'ana@example.test',
            'access' => ['enabled' => true, 'scope' => 'all_departments', 'send_invitation' => true],
        ], $headers)->assertCreated()
            ->assertJsonPath('data.access.conversation_scope', 'all_departments');

        $reference = ExternalReference::query()->where([
            'organization_id' => $organization->id, 'system' => 'erpro',
            'resource_type' => 'user', 'external_id' => '901',
        ])->sole();
        $professional = User::query()->findOrFail($reference->entity_id);
        $this->assertSame(User::ROLE_ATTENDANT, $professional->role);
        $this->assertEqualsCanonicalizing(
            [$commercial->id, $agenda->id],
            $professional->departments()->pluck('departments.id')->all(),
        );
        $this->assertNotContains($foreign->id, $professional->departments()->pluck('departments.id')->all());

        $newDepartment = Department::create([
            'organization_id' => $organization->id,
            'name' => 'Pós-venda',
            'slug' => 'pos-venda',
            'is_active' => true,
        ]);
        app(ErproMobileIdentityProvisioner::class)->provision($organization, [
            'id' => '901',
            'name' => 'Ana Profissional',
            'email' => 'ana@example.test',
            'role' => 'attendant',
        ]);
        $this->assertContains($newDepartment->id, $professional->departments()->pluck('departments.id')->all());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/management/professionals')
            && $request->method() === 'POST'
            && $request['access']['scope'] === 'all_departments'
            && $request['actor_id'] === (string) $manager->id);
    }

    public function test_scoped_professional_role_is_synchronized_and_old_tokens_revoked(): void
    {
        $organization = Organization::create(['name' => 'Perfis', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        $provisioner = app(ErproMobileIdentityProvisioner::class);
        $identity = ['id' => '901', 'name' => 'Ana', 'email' => 'ana@example.test', 'role' => 'attendant'];
        $user = $provisioner->provision($organization, $identity);
        $user->createToken('mobile', ['mobile']);
        $promoted = $provisioner->provision($organization, [...$identity, 'role' => 'admin', 'role_source' => 'felitalk']);
        $this->assertSame($user->id, $promoted->id);
        $this->assertSame(User::ROLE_ADMIN, $promoted->role);
        $this->assertSame(0, $promoted->tokens()->count());
        $demoted = $provisioner->provision($organization, [...$identity, 'role_source' => 'felitalk']);
        $this->assertSame(User::ROLE_ATTENDANT, $demoted->role);
    }

    public function test_erpro_identity_refresh_updates_name_and_invalidates_tokens_on_email_change(): void
    {
        $organization = Organization::create(['name' => 'Perfis', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid()]);
        $provisioner = app(ErproMobileIdentityProvisioner::class);
        $identity = ['id' => '901', 'name' => 'Anterior', 'email' => 'ana@example.test', 'role' => 'attendant'];
        $user = $provisioner->provision($organization, $identity);
        $internalEmail = $user->email;
        $user->createToken('mobile', ['mobile']);
        $updated = $provisioner->provision($organization, [...$identity, 'name' => 'Nome correto', 'email' => 'novo@example.test']);
        $this->assertSame($user->id, $updated->id);
        $this->assertSame('Nome correto', $updated->name);
        $this->assertSame($internalEmail, $updated->email);
        $this->assertSame(0, $updated->tokens()->count());
    }

    public function test_manager_cannot_request_professional_role_change(): void
    {
        $organization = Organization::create(['name' => 'Perfis', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        $manager = User::factory()->create(['organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER, 'is_active' => true]);
        Http::fake();
        $this->postJson('/api/v1/mobile/scheduling/management/professionals', [
            'name' => 'Ana', 'email' => 'ana@example.test',
            'access' => ['enabled' => true, 'scope' => 'all_departments', 'role' => 'admin'],
        ], ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_manual_payment_requires_erpro_identity_and_forwards_server_user_id(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $manager = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_MANAGER, 'is_active' => true]);
        $headers = ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken];
        Http::fake([
            '*/management/accounts*' => Http::response(['data' => [['id' => '2', 'name' => 'Caixa']]]),
            '*/appointments/42/manual-payment' => Http::response(['data' => ['status' => 'RECEIVED']], 201),
        ]);

        $this->getJson('/api/v1/mobile/scheduling/management/accounts', $headers)->assertOk();
        $this->postJson('/api/v1/mobile/scheduling/appointments/42/manual-payment',
            ['method' => 'cash', 'account_id' => 2], $headers)->assertForbidden();
        ExternalReference::create(['organization_id' => $pilot->id, 'entity_type' => User::class,
            'entity_id' => $manager->id, 'system' => 'erpro', 'resource_type' => 'user', 'external_id' => '501']);
        $this->postJson('/api/v1/mobile/scheduling/appointments/42/manual-payment',
            ['method' => 'cash', 'account_id' => 2, 'erpro_user_id' => 999], $headers)
            ->assertCreated()->assertJsonPath('data.status', 'RECEIVED');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments/42/manual-payment')
            && $request['erpro_user_id'] === 501 && $request['actor_role'] === 'manager');
    }

    public function test_infinite_tap_poc_forwards_only_linked_manager_and_server_identity(): void
    {
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'licensing_external_id' => (string) Str::uuid(),
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('mobile.infinite_tap_poc_organization_id', $pilot->id);
        config()->set('mobile.infinitepay_new_operations_enabled', true);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $manager = User::factory()->create(['organization_id' => $pilot->id,
            'role' => User::ROLE_MANAGER, 'is_active' => true]);
        $headers = ['Authorization' => 'Bearer '.$manager->createToken('mobile', ['mobile'])->plainTextToken];
        $orderId = (string) Str::uuid();
        Http::fake([
            '*/appointments/42/infinite-tap/attempts' => Http::response(['data' => ['order_id' => $orderId]], 201),
            "*/infinite-tap/attempts/{$orderId}/return" => Http::response(['data' => ['status' => 'RETURNED_UNVERIFIED']]),
        ]);

        $this->postJson('/api/v1/mobile/scheduling/appointments/42/infinite-tap/attempts',
            ['payment_method' => 'debit', 'installments' => 1], $headers)->assertForbidden();
        Http::assertSentCount(0);
        config()->set('mobile.infinite_tap_poc_organization_id', $pilot->id + 1);
        $this->postJson('/api/v1/mobile/scheduling/appointments/42/infinite-tap/attempts',
            ['payment_method' => 'debit', 'installments' => 1], $headers)->assertNotFound();
        config()->set('mobile.infinite_tap_poc_organization_id', $pilot->id);
        config()->set('mobile.infinitepay_new_operations_enabled', true);
        ExternalReference::create(['organization_id' => $pilot->id, 'entity_type' => User::class,
            'entity_id' => $manager->id, 'system' => 'erpro', 'resource_type' => 'user', 'external_id' => '501']);
        $this->postJson('/api/v1/mobile/scheduling/appointments/42/infinite-tap/attempts',
            ['payment_method' => 'debit', 'installments' => 1, 'erpro_user_id' => 999], $headers)
            ->assertCreated()->assertJsonPath('data.order_id', $orderId);
        $this->postJson("/api/v1/mobile/scheduling/infinite-tap/attempts/{$orderId}/return",
            ['order_id' => $orderId, 'handle' => 'test', 'merchant_document' => '12345678901', 'nsu' => '123'],
            $headers)->assertOk()->assertJsonPath('data.status', 'RETURNED_UNVERIFIED');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/appointments/42/infinite-tap/attempts')
            && $request['erpro_user_id'] === 501 && $request['actor_role'] === 'manager');
    }

    public function test_erpro_ticket_exchange_creates_separate_mobile_identity_without_erpro_password(): void
    {
        $externalId = (string) Str::uuid();
        $pilot = Organization::create(['name' => 'Piloto', 'is_active' => true,
            'licensing_external_id' => $externalId,
            'settings' => ['feature_entitlements' => ['scheduling.enabled' => true]]]);
        config()->set('mobile.pilot_organization_ids', [$pilot->id]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        $existing = User::factory()->create(['organization_id' => $pilot->id, 'role' => User::ROLE_ADMIN,
            'email' => 'owner@example.test', 'is_active' => true]);
        Http::fake(['*/mobile/exchange' => Http::response([
            'tenant_external_id' => $externalId,
            'user' => ['id' => '78', 'name' => 'Proprietário', 'email' => $existing->email, 'role' => 'admin'],
        ])]);

        $response = $this->postJson('/api/v1/mobile/erpro-exchange', [
            'ticket' => str_repeat('a', 80), 'tenant_external_id' => $externalId, 'device_name' => 'SM G780G',
        ])->assertOk();
        $this->assertNotSame($existing->id, $response->json('user.id'));
        $this->getJson('/api/v1/mobile/me', ['Authorization' => 'Bearer '.$response->json('token')])
            ->assertOk()->assertJsonPath('user.organization.id', $pilot->id);
        $this->assertDatabaseHas('external_references', ['organization_id' => $pilot->id,
            'entity_type' => User::class, 'entity_id' => $response->json('user.id'), 'system' => 'erpro',
            'resource_type' => 'user', 'external_id' => '78']);
        $second = $this->postJson('/api/v1/mobile/erpro-exchange', [
            'ticket' => str_repeat('b', 80), 'tenant_external_id' => $externalId, 'device_name' => 'SM G780G',
        ])->assertOk();
        $this->assertSame($response->json('user.id'), $second->json('user.id'));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['ticket'] === str_repeat('a', 80)
            && $request->hasHeader('X-ERPRO-TENANT-ID', $externalId));
    }

    public function test_erpro_exchange_and_local_invite_account_can_use_mobile_without_agenda(): void
    {
        $externalId = (string) Str::uuid();
        $organization = Organization::create([
            'name' => 'Atendimento sintético', 'is_active' => true, 'licensing_status' => 'licensed',
            'provisioning_status' => 'provisioned', 'licensing_external_id' => $externalId,
        ]);
        $license = OrganizationLicense::create([
            'organization_id' => $organization->id, 'erpro_tenant_id' => $externalId,
            'credentials' => [], 'checked_at' => now(), 'last_validated_at' => now(),
            'valid_until' => now()->addDay(), 'snapshot' => [
                'schema_version' => 2, 'valid' => true, 'status' => 'licensed',
                'commercial_contract' => ['entitlements' => [
                    'attendance' => true, 'mobile.access' => true, 'scheduling.enabled' => false,
                ]],
            ],
        ]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true]);
        config()->set('scheduling.base_url', 'https://erpro.example.test');
        config()->set('event_engine.erpro_saas_client_id', 'test-client');
        config()->set('event_engine.erpro_saas_client_secret', 'test-secret');
        Http::fake(['*/mobile/exchange' => Http::response([
            'tenant_external_id' => $externalId,
            'user' => ['id' => '88', 'name' => 'Gestor sintético', 'email' => 'owner@example.test', 'role' => 'admin'],
        ])]);

        $local = $this->postJson('/api/v1/mobile/login', [
            'email' => $admin->email, 'password' => 'password', 'device_name' => 'Teste',
        ])->assertOk();
        $this->assertFalse($local->json('user.capabilities')['scheduling.enabled']);
        $remote = $this->postJson('/api/v1/mobile/erpro-exchange', [
            'ticket' => str_repeat('a', 80), 'tenant_external_id' => $externalId, 'device_name' => 'Teste',
        ])->assertOk();
        $headers = ['Authorization' => 'Bearer '.$remote->json('token')];
        $this->getJson('/api/v1/mobile/onboarding', $headers)->assertOk()
            ->assertJsonPath('readiness.capabilities.scheduling.status', 'unavailable');
        $this->getJson('/api/v1/mobile/scheduling/professionals', $headers)->assertForbidden();
        $snapshot = $license->snapshot;
        $snapshot['commercial_contract']['entitlements']['mobile.access'] = false;
        $license->update(['snapshot' => $snapshot]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/mobile/me', $headers)->assertForbidden();
        Http::assertSentCount(1);
    }

    private function conversation(Organization $organization, string $name): Conversation
    {
        $department = Department::create([
            'organization_id' => $organization->id, 'name' => 'Atendimento',
            'slug' => 'atendimento-'.$organization->id, 'is_default' => true, 'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id, 'name' => 'Canal', 'provider' => 'evolution_go',
            'instance_key' => 'mobile-'.$organization->id, 'base_url' => 'https://example.test',
            'api_key' => 'test', 'status' => 'connected', 'is_active' => true,
        ]);
        $contact = Contact::create([
            'organization_id' => $organization->id, 'name' => $name,
            'phone' => '551199999'.str_pad((string) $organization->id, 4, '0', STR_PAD_LEFT),
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id, 'current_department_id' => $department->id,
            'status' => 'waiting', 'origin' => 'whatsapp',
            'last_message' => 'Mensagem piloto', 'last_message_at' => now(),
        ]);
        ConversationMessage::create([
            'organization_id' => $organization->id, 'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'inbound',
            'sender_type' => 'contact', 'body' => 'Mensagem piloto', 'status' => 'received',
        ]);

        return $conversation;
    }
}
