<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\EmbeddedSession;
use App\Models\IntegrationApplication;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmbeddedIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        $org = Organization::create(['name' => 'Empresa', 'is_active' => true, 'plan' => 'pro']);
        $user = User::factory()->create(['organization_id' => $org->id, 'role' => 'attendant', 'is_active' => true]);
        $dept = Department::create(['organization_id' => $org->id, 'name' => 'Suporte', 'slug' => 'suporte', 'is_active' => true]);
        $user->departments()->attach($dept, ['organization_id' => $org->id, 'role' => 'attendant', 'is_active' => true]);
        $contact = Contact::create(['organization_id' => $org->id, 'name' => 'Cliente Integrado', 'phone' => '5511999998888']);
        $instance = WhatsappInstance::create(['organization_id' => $org->id, 'name' => 'Canal', 'provider' => 'evolution_go', 'instance_key' => 'test', 'base_url' => 'https://example.invalid', 'api_key' => 'test']);
        $conversation = Conversation::create(['organization_id' => $org->id, 'contact_id' => $contact->id, 'whatsapp_instance_id' => $instance->id, 'current_department_id' => $dept->id, 'status' => 'waiting', 'origin' => 'whatsapp']);
        $app = IntegrationApplication::create(['organization_id' => $org->id, 'name' => 'Sistema Externo', 'client_id' => 'test-client', 'secret_hash' => hash('sha256', 'test-secret'), 'allowed_origins' => ['https://sistema.example.com'], 'permissions' => ['read', 'reply', 'manage']]);
        $app->identities()->create(['external_user_id' => 'user-27', 'user_id' => $user->id]);

        return [$app, $user, $conversation];
    }

    private function issue(Conversation $conversation, array $overrides = [])
    {
        return $this->withHeaders(['X-Client-Id' => 'test-client', 'Authorization' => 'Bearer test-secret'])
            ->postJson('/api/v1/embed/sessions', array_merge(['external_user_id' => 'user-27', 'conversation_id' => $conversation->id, 'parent_origin' => 'https://sistema.example.com'], $overrides));
    }

    private function open(Conversation $conversation): string
    {
        $url = $this->issue($conversation)->assertCreated()->json('url');

        return $this->get($url)->assertRedirect()->headers->get('Location');
    }

    public function test_embedded_access_is_scoped_and_does_not_log_into_portal(): void
    {
        [$app, $user, $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $this->get($url)->assertOk()->assertSee('Cliente Integrado')->assertSee('embedded-workspace')->assertDontSee('id="sidebar"', false)
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://sistema.example.com");
        $this->assertGuest('web');
        $this->getJson($url.'/messages/latest')->assertOk()->assertJsonPath('conversation.can_reply', true);
        $this->get('/settings/organization')->assertRedirect('/login');
    }

    public function test_polling_lifecycle_permissions_require_embedded_manage_permission(): void
    {
        [$app, $user, $conversation] = $this->fixture();
        $user->departments()->updateExistingPivot($conversation->current_department_id, ['role' => 'manager']);
        $app->update(['permissions' => ['read', 'reply']]);
        $url = $this->open($conversation);
        $this->getJson($url.'/messages/latest')->assertOk()
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', false);
        $conversation->update(['status' => 'closed', 'closed_at' => now()]);
        $this->getJson($url.'/messages/latest')->assertOk()
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', false);
        $app->update(['permissions' => ['read', 'reply', 'manage']]);
        $this->getJson($url.'/messages/latest')->assertOk()
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', true);
    }

    public function test_rejects_invalid_credentials_origin_and_identity(): void
    {
        [, , $conversation] = $this->fixture();
        $this->postJson('/api/v1/embed/sessions', [])->assertUnauthorized();
        $this->issue($conversation, ['parent_origin' => 'https://attacker.example'])->assertUnprocessable();
        $this->issue($conversation, ['external_user_id' => 'unknown'])->assertNotFound();
    }

    public function test_exchange_is_single_use_and_expires(): void
    {
        [, , $conversation] = $this->fixture();
        $url = $this->issue($conversation)->assertCreated()->json('url');
        $this->get($url)->assertRedirect();
        $this->get($url)->assertStatus(410);
        $second = $this->issue($conversation)->assertCreated()->json('url');
        $this->travel(61)->seconds();
        $this->get($second)->assertStatus(410);
    }

    public function test_session_requires_browser_binding_and_matching_conversation(): void
    {
        [, , $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $other = $conversation->replicate();
        $other->save();
        $grant = EmbeddedSession::first();
        $this->get(route('embed.conversations.show', [$grant->id, $other->id]))->assertForbidden();
        $this->flushSession();
        $this->get($url)->assertUnauthorized();
    }

    public function test_revocation_and_session_expiry_are_enforced(): void
    {
        [$app, , $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $app->update(['is_active' => false]);
        $this->get($url)->assertForbidden();
        $app->update(['is_active' => true]);
        $this->travel(61)->minutes();
        $this->get($url)->assertUnauthorized();
    }

    public function test_read_only_application_cannot_send_or_manage(): void
    {
        [$app, , $conversation] = $this->fixture();
        $app->update(['permissions' => ['read']]);
        $url = $this->open($conversation);
        $this->get($url)->assertOk();
        $this->getJson($url.'/messages/latest')->assertOk()->assertJsonPath('conversation.can_reply', false);
        $this->postJson($url.'/messages', ['body' => 'Olá'])->assertForbidden();
        $this->post($url.'/close')->assertForbidden();
    }

    public function test_context_is_escaped_and_credentials_are_not_rendered(): void
    {
        [, , $conversation] = $this->fixture();
        $url = $this->issue($conversation, ['context' => [['label' => 'Pedido', 'value' => '<script>alert(1)</script>']]])->assertCreated()->json('url');
        $location = $this->get($url)->headers->get('Location');
        $this->get($location)->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('test-secret');
    }

    public function test_inactive_user_and_cross_tenant_conversation_are_rejected(): void
    {
        [, $user, $conversation] = $this->fixture();
        $user->update(['is_active' => false]);
        $this->issue($conversation)->assertForbidden();
        $user->update(['is_active' => true]);
        $other = Organization::create(['name' => 'Outra empresa', 'is_active' => true]);
        $conversation->update(['organization_id' => $other->id]);
        $this->issue($conversation)->assertNotFound();
    }

    public function test_send_records_the_linked_attendant_and_poll_stays_embedded(): void
    {
        [, $user, $conversation] = $this->fixture();
        Http::fake(['*' => Http::response(['key' => ['id' => 'mock-message']])]);
        $url = $this->open($conversation);
        $this->postJson($url.'/messages', ['body' => 'Olá, como posso ajudar?'])->assertOk()->assertJsonPath('success', true);
        $message = $conversation->messages()->firstOrFail();
        $this->assertSame($user->id, $message->sender_user_id);
        $this->assertGuest('web');
        $this->getJson($url.'/messages/latest')->assertOk()->assertJsonPath('messages.0.id', $message->id);
        $this->get($url)->assertOk()->assertSee('/embed/', false)->assertSee('Olá, como posso ajudar?');
    }

    public function test_restricts_business_commands_and_rechecks_department_access(): void
    {
        [, $user, $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $this->postJson($url.'/messages', ['body' => '/cobrar'])->assertForbidden();
        $this->assertDatabaseCount('conversation_messages', 0);
        $user->departments()->detach();
        $this->get($url)->assertForbidden();
    }

    public function test_rechecks_identity_and_origin_revocation(): void
    {
        [$app, , $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $app->identities()->update(['is_active' => false]);
        $this->get($url)->assertForbidden();
        $app->identities()->update(['is_active' => true]);
        $app->update(['allowed_origins' => ['https://other.example.com']]);
        $this->get($url)->assertForbidden();
    }

    public function test_an_existing_portal_login_is_preserved(): void
    {
        [, , $conversation] = $this->fixture();
        $admin = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => 'admin']);
        $this->actingAs($admin, 'web');
        $url = $this->open($conversation);
        $this->get($url)->assertOk();
        $this->assertAuthenticatedAs($admin, 'web');
        $this->get('/settings/organization')->assertOk();
    }

    public function test_attachment_upload_and_download_remain_scoped(): void
    {
        [, , $conversation] = $this->fixture();
        Storage::fake('local');
        Http::fake(['*' => Http::response(['key' => ['id' => 'mock-document']])]);
        $url = $this->open($conversation);
        $this->postJson($url.'/attachments', [
            'attachment' => UploadedFile::fake()->create('Documento.pdf', 10, 'application/pdf'),
        ])->assertOk()->assertJsonPath('success', true);
        $attachment = $conversation->attachments()->firstOrFail();
        $this->get($url.'/attachments/'.$attachment->id)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $other = $conversation->replicate();
        $other->save();
        $attachment->update(['conversation_id' => $other->id]);
        $this->get($url.'/attachments/'.$attachment->id)->assertNotFound();
    }

    public function test_management_redirect_stays_inside_the_embed(): void
    {
        [, $user, $conversation] = $this->fixture();
        $url = $this->open($conversation);
        $this->post($url.'/assign')->assertRedirect($url);
        $this->assertSame($user->id, $conversation->fresh()->assigned_user_id);
    }
}
