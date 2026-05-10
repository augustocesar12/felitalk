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

class ReportSlaTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_update_department_sla_fields(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'is_active' => true,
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
                'sla_department_first_response_minutes' => '120',
                'sla_notify_responsible_after_minutes' => '60',
                'sla_notify_attendant_after_minutes' => '30',
                'business_hours' => [
                    1 => [
                        'is_closed' => '0',
                        'intervals' => [
                            ['opens_at' => '08:00', 'closes_at' => '18:00'],
                        ],
                    ],
                ],
            ])
            ->assertRedirect('/settings/departments');

        $this->assertDatabaseHas('departments', [
            'id' => $department->id,
            'sla_department_first_response_minutes' => 120,
            'sla_attendant_first_response_minutes' => 120,
            'sla_notify_responsible_after_minutes' => 60,
            'sla_notify_attendant_after_minutes' => 30,
        ]);
    }

    public function test_admin_can_open_reports_page_and_see_sla_labels(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao de Eixo',
            'slug' => 'coordenacao-eixo',
            'is_active' => true,
            'sla_department_first_response_minutes' => 120,
            'sla_attendant_first_response_minutes' => 120,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Augusto Cesar',
            'phone' => '5511999999999',
            'contact_type' => 'community',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'principal',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'token',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Preciso falar com a coordenacao.',
            'last_message_at' => now()->subMinutes(130),
            'unread_count' => 1,
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Preciso falar com a coordenacao.',
            'status' => 'received',
            'received_at' => now()->subMinutes(130),
        ]);

        $this->actingAs($admin)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Relatorios e SLA')
            ->assertSee('Coordenacao de Eixo')
            ->assertSee('Saude do SLA')
            ->assertSee('Atrasados agora')
            ->assertSee('Fila critica')
            ->assertSee('SLA departamento')
            ->assertSee('Volume diario')
            ->assertSee('Sem responsavel')
            ->assertSee('Fora do horario')
            ->assertSee('Produtividade por atendente')
            ->assertSee('Transferencias entre departamentos')
            ->assertSee('Transferencias entre atendentes');
    }
}
