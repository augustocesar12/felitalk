<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentHierarchySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_create_department_with_parent_hierarchy(): void
    {
        $organization = $this->createOrganization();
        $parent = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->post('/settings/departments', [
                'name' => 'Coordenacao',
                'slug' => 'coordenacao',
                'notification_email' => 'coordenacao@example.test',
                'hierarchy_name' => 'Academico',
                'parent_department_id' => $parent->id,
                'sort_order' => 2,
                'is_active' => '1',
            ])
            ->assertRedirect('/settings/departments');

        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'notification_email' => 'coordenacao@example.test',
            'hierarchy_name' => 'Academico',
            'parent_department_id' => $parent->id,
            'is_public_entry' => true,
        ]);
    }

    public function test_manager_can_create_internal_department_that_only_receives_internal_transfers(): void
    {
        $organization = $this->createOrganization();
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->post('/settings/departments', [
                'name' => 'Direcao',
                'slug' => 'direcao',
                'hierarchy_name' => 'Diretoria',
                'sort_order' => 50,
                'is_active' => '1',
                'is_public_entry' => '0',
            ])
            ->assertRedirect('/settings/departments');

        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'name' => 'Direcao',
            'is_public_entry' => false,
        ]);
    }

    public function test_manager_can_render_department_and_attendant_forms(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($user)
            ->get('/settings/departments/create')
            ->assertOk()
            ->assertSee('Novo departamento')
            ->assertSee('Departamento pai')
            ->assertSee('Horario do departamento')
            ->assertSee('Aplicar seg-sex, 08h-18h');

        $this->actingAs($user)
            ->get('/settings/attendants/create')
            ->assertOk()
            ->assertSee('Novo atendente')
            ->assertSee($department->name)
            ->assertSee('Pode ver historico de subordinados')
            ->assertSee('WhatsApp para notificacoes')
            ->assertSee('Horario do atendente')
            ->assertSee('Aplicar seg-sex, 08h-18h');
    }

    public function test_manager_can_create_attendant_with_department_memberships(): void
    {
        $organization = $this->createOrganization();
        $secretaria = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $coordenacao = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $secretaria->id,
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->post('/settings/attendants', [
                'name' => 'Ana Atendimento',
                'email' => 'ana@example.test',
                'phone' => '5511999999999',
                'password' => 'secret123',
                'role' => User::ROLE_ATTENDANT,
                'is_active' => '1',
                'business_hours' => [
                    1 => [
                        'is_unavailable' => '0',
                        'intervals' => [
                            ['starts_at' => '07:30', 'ends_at' => '10:00'],
                            ['starts_at' => '13:00', 'ends_at' => '15:30'],
                            ['starts_at' => '17:00', 'ends_at' => '21:00'],
                        ],
                    ],
                    0 => ['is_unavailable' => '1', 'intervals' => []],
                ],
                'memberships' => [
                    $secretaria->id => [
                        'enabled' => '1',
                        'role' => 'responsible',
                        'job_title' => 'Supervisora',
                        'hierarchy_level' => '10',
                        'can_view_descendant_histories' => '1',
                    ],
                    $coordenacao->id => [
                        'enabled' => '1',
                        'role' => 'viewer',
                        'job_title' => 'Observadora',
                        'hierarchy_level' => '90',
                        'can_view_descendant_histories' => '0',
                    ],
                ],
            ])
            ->assertRedirect('/settings/attendants');

        $user = User::query()->where('email', 'ana@example.test')->firstOrFail();

        $this->assertSame(User::ROLE_ATTENDANT, $user->role);
        $this->assertSame('5511999999999', $user->phone);
        $this->assertTrue($user->belongsToDepartment($secretaria->id));
        $this->assertTrue($user->belongsToDepartment($coordenacao->id));
        $this->assertDatabaseHas('department_user', [
            'user_id' => $user->id,
            'department_id' => $secretaria->id,
            'role' => 'responsible',
            'job_title' => 'Supervisora',
            'hierarchy_level' => 10,
            'can_view_descendant_histories' => true,
        ]);
        $this->assertDatabaseHas('user_business_hours', [
            'user_id' => $user->id,
            'day_of_week' => 1,
            'interval_order' => 1,
            'starts_at' => '07:30',
            'ends_at' => '10:00',
            'is_unavailable' => false,
        ]);
        $this->assertDatabaseHas('user_business_hours', [
            'user_id' => $user->id,
            'day_of_week' => 1,
            'interval_order' => 2,
            'starts_at' => '13:00',
            'ends_at' => '15:30',
            'is_unavailable' => false,
        ]);
        $this->assertDatabaseHas('user_business_hours', [
            'user_id' => $user->id,
            'day_of_week' => 1,
            'interval_order' => 3,
            'starts_at' => '17:00',
            'ends_at' => '21:00',
            'is_unavailable' => false,
        ]);
    }

    public function test_manager_can_create_attendant_without_country_code_and_system_prefixes_brazil_code(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->post('/settings/attendants', [
                'name' => 'Ana Atendimento',
                'email' => 'ana-sem-ddi@example.test',
                'phone' => '11999999999',
                'password' => 'secret123',
                'role' => User::ROLE_ATTENDANT,
                'is_active' => '1',
                'memberships' => [
                    $department->id => [
                        'enabled' => '1',
                        'role' => 'attendant',
                        'hierarchy_level' => '100',
                        'can_view_descendant_histories' => '0',
                    ],
                ],
            ])
            ->assertRedirect('/settings/attendants');

        $this->assertDatabaseHas('users', [
            'organization_id' => $organization->id,
            'email' => 'ana-sem-ddi@example.test',
            'phone' => '5511999999999',
        ]);
    }

    public function test_manager_can_update_department_with_multiple_intervals_per_day(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'is_active' => true,
            'sort_order' => 2,
            'show_attendant_name_on_messages' => false,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->put("/settings/departments/{$department->id}", [
                'name' => 'Coordenacao',
                'slug' => 'coordenacao',
                'is_active' => '1',
                'is_public_entry' => '1',
                'business_hours' => [
                    1 => [
                        'is_closed' => '0',
                        'intervals' => [
                            ['opens_at' => '07:30', 'closes_at' => '10:00'],
                            ['opens_at' => '13:00', 'closes_at' => '15:30'],
                            ['opens_at' => '17:00', 'closes_at' => '21:00'],
                        ],
                    ],
                ],
            ])
            ->assertRedirect('/settings/departments');

        $this->assertDatabaseHas('department_business_hours', [
            'department_id' => $department->id,
            'day_of_week' => 1,
            'interval_order' => 1,
            'opens_at' => '07:30',
            'closes_at' => '10:00',
            'is_closed' => false,
        ]);
        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'show_attendant_name_on_messages' => false,
        ]);
        $this->assertDatabaseHas('department_business_hours', [
            'department_id' => $department->id,
            'day_of_week' => 1,
            'interval_order' => 2,
            'opens_at' => '13:00',
            'closes_at' => '15:30',
            'is_closed' => false,
        ]);
        $this->assertDatabaseHas('department_business_hours', [
            'department_id' => $department->id,
            'day_of_week' => 1,
            'interval_order' => 3,
            'opens_at' => '17:00',
            'closes_at' => '21:00',
            'is_closed' => false,
        ]);
    }

    public function test_history_visibility_is_scoped_by_department_and_hierarchy(): void
    {
        $organization = $this->createOrganization();
        $secretaria = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $coordenacao = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $secretaria->id,
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Instancia Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'empresa-main',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Cliente Teste',
            'phone' => '5511999999999',
            'contact_type' => 'unknown',
        ]);

        $oldConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $coordenacao->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subDay(),
        ]);
        $newConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $secretaria->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Nova abertura',
            'last_message_at' => now(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $oldConversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Historico da secretaria',
            'status' => 'received',
            'received_at' => now()->subHours(4),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $oldConversation->id,
            'department_id' => $coordenacao->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Historico da coordenacao',
            'status' => 'sent',
            'sent_at' => now()->subHours(3),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $newConversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Novo atendimento da secretaria',
            'status' => 'received',
            'received_at' => now()->subHours(1),
        ]);

        $secretary = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $secretaria->users()->attach($secretary->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'hierarchy_level' => 100,
            'can_view_descendant_histories' => false,
            'is_active' => true,
        ]);

        $coordinator = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $coordenacao->users()->attach($coordinator->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'hierarchy_level' => 100,
            'can_view_descendant_histories' => false,
            'is_active' => true,
        ]);

        $supervisor = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $secretaria->users()->attach($supervisor->id, [
            'organization_id' => $organization->id,
            'role' => 'responsible',
            'hierarchy_level' => 10,
            'can_view_descendant_histories' => true,
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($secretary)
            ->get("/conversations/{$newConversation->id}")
            ->assertOk()
            ->assertSee('Historico da secretaria')
            ->assertSee('Novo atendimento da secretaria')
            ->assertDontSee('Historico da coordenacao');

        $this->actingAs($coordinator)
            ->get("/conversations/{$oldConversation->id}")
            ->assertOk()
            ->assertSee('Historico da coordenacao')
            ->assertDontSee('Historico da secretaria')
            ->assertDontSee('Novo atendimento da secretaria');

        $this->actingAs($supervisor)
            ->get("/conversations/{$newConversation->id}")
            ->assertOk()
            ->assertSee('Historico da secretaria')
            ->assertSee('Novo atendimento da secretaria')
            ->assertSee('Historico da coordenacao');

        $this->actingAs($admin)
            ->get("/conversations/{$newConversation->id}")
            ->assertOk()
            ->assertSee('Historico da secretaria')
            ->assertSee('Novo atendimento da secretaria')
            ->assertSee('Historico da coordenacao');
    }

    private function createOrganization(): Organization
    {
        return Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
    }
}
