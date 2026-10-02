<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\CustomerCompany;
use App\Models\Department;
use App\Models\Organization;
use App\Models\Student;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_list_create_and_update_contacts_including_candidates(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
            'settings' => ['feature_entitlements' => ['school' => true]],
        ]);

        $student = Student::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Aluno Base',
            'contact_type' => 'student',
            'relationship' => 'student',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->get('/settings/contacts')
            ->assertOk()
            ->assertSee('Contatos')
            ->assertSee('Novo contato')
            ->assertSee('data-swal-confirm', false);

        $this->actingAs($manager)
            ->post('/settings/contacts', [
                'name' => 'Juliana Rocha',
                'phone' => '5511998877665',
                'email' => 'juliana@example.test',
                'document' => '',
                'contact_type' => 'candidate',
                'is_active' => '1',
                'relationship' => 'candidata',
                'notes' => 'Contato de candidatura.',
                'student_ids' => [],
                'new_students' => '',
                'classroom_ids' => [],
                'new_classrooms' => '',
                'tag_ids' => [],
                'new_tags' => '',
            ])
            ->assertRedirect('/settings/contacts');

        $contact = Contact::query()->where('phone', '5511998877665')->firstOrFail();
        $this->assertSame('candidate', $contact->contact_type);
        $this->assertSame('Juliana Rocha', $contact->name);

        $this->actingAs($manager)
            ->put("/settings/contacts/{$contact->id}", [
                'name' => 'Juliana Rocha Atualizada',
                'phone' => '5511998877665',
                'email' => 'juliana.rocha@example.test',
                'document' => '12345678900',
                'contact_type' => 'parent',
                'is_active' => '1',
                'relationship' => 'mae',
                'notes' => 'Agora vinculada ao aluno.',
                'student_ids' => [$student->id],
                'new_students' => '',
                'classroom_ids' => [],
                'new_classrooms' => '',
                'tag_ids' => [],
                'new_tags' => '',
            ])
            ->assertRedirect('/settings/contacts');

        $contact->refresh();
        $this->assertSame('Juliana Rocha Atualizada', $contact->name);
        $this->assertSame('parent', $contact->contact_type);
        $this->assertSame('Aluno Base', $contact->student_name);
    }

    public function test_generic_contact_screen_hides_school_fields_and_syncs_multiple_companies(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
            'settings' => ['feature_entitlements' => ['school' => false]],
        ]);
        $foreign = Organization::query()->create([
            'name' => 'Outro tenant',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);
        $first = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'Empresa Um']);
        $second = CustomerCompany::query()->create(['organization_id' => $organization->id, 'legal_name' => 'Empresa Dois']);
        $foreignCompany = CustomerCompany::query()->create(['organization_id' => $foreign->id, 'legal_name' => 'Empresa Externa']);

        $this->actingAs($manager)
            ->get('/settings/contacts/create')
            ->assertOk()
            ->assertSee('Empresas vinculadas')
            ->assertSee('Empresa Um')
            ->assertDontSee('Alunos vinculados')
            ->assertDontSee('Criar novas turmas')
            ->assertDontSee('Empresa Externa');

        $this->actingAs($manager)
            ->post('/settings/contacts', [
                'name' => 'Contato empresarial',
                'phone' => '5511987654321',
                'contact_type' => 'prospect',
                'is_active' => '1',
                'customer_company_ids' => [$first->id, $second->id],
            ])
            ->assertRedirect('/settings/contacts');

        $contact = Contact::query()->where('phone', '5511987654321')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            [$first->id, $second->id],
            $contact->customerCompanies()->pluck('customer_companies.id')->all(),
        );

        $this->actingAs($manager)
            ->put("/settings/contacts/{$contact->id}", [
                'name' => 'Contato empresarial',
                'phone' => '5511987654321',
                'contact_type' => 'prospect',
                'is_active' => '1',
                'customer_company_ids' => [$second->id],
            ])
            ->assertRedirect('/settings/contacts');

        $this->assertSame(
            [$second->id],
            $contact->customerCompanies()->pluck('customer_companies.id')->all(),
        );

        $this->actingAs($manager)
            ->put("/settings/contacts/{$contact->id}", [
                'name' => 'Contato empresarial',
                'phone' => '5511987654321',
                'contact_type' => 'prospect',
                'is_active' => '1',
                'customer_company_ids' => [$foreignCompany->id],
            ])
            ->assertSessionHasErrors('customer_company_ids.0');

        $this->assertSame(
            [$second->id],
            $contact->customerCompanies()->pluck('customer_companies.id')->all(),
        );
    }

    public function test_attendant_cannot_access_contact_settings(): void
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
            ->get('/settings/contacts')
            ->assertForbidden();
    }

    public function test_department_manager_can_access_contact_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($manager->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/settings/contacts')
            ->assertOk();
    }

    public function test_manager_can_inactivate_reactivate_and_delete_contact_without_conversations(): void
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

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Contato Solto',
            'phone' => '5511990000001',
            'contact_type' => 'candidate',
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->patch("/settings/contacts/{$contact->id}/toggle-active")
            ->assertRedirect('/settings/contacts');

        $this->assertFalse($contact->fresh()->is_active);

        $this->actingAs($manager)
            ->patch("/settings/contacts/{$contact->id}/toggle-active")
            ->assertRedirect('/settings/contacts');

        $this->assertTrue($contact->fresh()->is_active);

        $this->actingAs($manager)
            ->delete("/settings/contacts/{$contact->id}")
            ->assertRedirect('/settings/contacts');

        $this->assertDatabaseMissing('contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_manager_cannot_delete_contact_with_conversations_and_should_inactivate_instead(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Entrada',
            'slug' => 'entrada',
            'is_default' => true,
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia 1',
            'provider' => 'evolution_go',
            'instance_key' => 'instancia_1',
            'base_url' => 'https://evolution.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Contato com historico',
            'phone' => '5511990000002',
            'contact_type' => 'candidate',
            'is_active' => true,
        ]);

        $contact->conversations()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'requires_human' => true,
            'bot_enabled' => false,
        ]);

        $this->actingAs($manager)
            ->delete("/settings/contacts/{$contact->id}")
            ->assertRedirect('/settings/contacts');

        $this->assertDatabaseHas('contacts', [
            'id' => $contact->id,
        ]);
    }

    public function test_manager_can_anonymize_contact_with_history_preserving_record(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Entrada',
            'slug' => 'entrada',
            'is_default' => true,
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia 1',
            'provider' => 'evolution_go',
            'instance_key' => 'instancia_1',
            'base_url' => 'https://evolution.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Contato LGPD',
            'phone' => '5511990000003',
            'email' => 'lgpd@example.test',
            'document' => '99999999999',
            'contact_type' => 'candidate',
            'notes' => 'Historico preservado.',
            'is_active' => true,
        ]);

        $contact->conversations()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subDays(10),
            'requires_human' => true,
            'bot_enabled' => false,
        ]);

        $this->actingAs($manager)
            ->patch("/settings/contacts/{$contact->id}/anonymize")
            ->assertRedirect('/settings/contacts');

        $contact->refresh();

        $this->assertSame('Titular anonimizado', $contact->name);
        $this->assertNull($contact->email);
        $this->assertNull($contact->document);
        $this->assertFalse($contact->is_active);
        $this->assertStringStartsWith('anon-', $contact->phone);
        $this->assertNotEmpty($contact->metadata['anonymized_at'] ?? null);
    }
}
