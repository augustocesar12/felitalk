<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Organization;
use App\Models\PrivacyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrivacyRequestManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_register_and_resolve_privacy_request_with_contact_anonymization(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->get('/settings/privacy-requests')
            ->assertOk()
            ->assertSee('Solicitacoes LGPD');

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Titular Teste',
            'phone' => '5511991111111',
            'email' => 'titular@example.test',
            'document' => '12345678900',
            'contact_type' => 'parent',
            'notes' => 'Dado pessoal.',
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->post('/settings/privacy-requests', [
                'contact_id' => $contact->id,
                'requester_name' => 'Titular Teste',
                'requester_email' => 'titular@example.test',
                'requester_phone' => '5511991111111',
                'request_type' => PrivacyRequest::TYPE_ANONYMIZATION,
                'notes' => 'Solicito anonimizar meus dados.',
            ])
            ->assertRedirect('/settings/privacy-requests');

        $privacyRequest = PrivacyRequest::query()->firstOrFail();

        $this->actingAs($manager)
            ->patch("/settings/privacy-requests/{$privacyRequest->id}", [
                'status' => PrivacyRequest::STATUS_RESOLVED,
                'resolution_notes' => 'Atendido.',
                'apply_contact_anonymization' => '1',
            ])
            ->assertRedirect('/settings/privacy-requests');

        $contact->refresh();
        $privacyRequest->refresh();

        $this->assertSame('Titular anonimizado', $contact->name);
        $this->assertNull($contact->email);
        $this->assertNull($contact->document);
        $this->assertFalse($contact->is_active);
        $this->assertStringStartsWith('anon-', $contact->phone);
        $this->assertNotEmpty($contact->metadata['anonymized_at'] ?? null);
        $this->assertSame(PrivacyRequest::STATUS_RESOLVED, $privacyRequest->status);
        $this->assertSame($manager->id, $privacyRequest->resolved_by);
    }

    public function test_attendant_cannot_access_privacy_request_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($attendant)
            ->get('/settings/privacy-requests')
            ->assertForbidden();
    }
}
