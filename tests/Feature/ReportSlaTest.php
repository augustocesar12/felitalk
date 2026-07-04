<?php

namespace Tests\Feature;

use App\Models\ApiUsageLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
            ->assertSee('Atendimentos')
            ->assertSee('Mensagens totais')
            ->assertSee('Mensagens de atendentes')
            ->assertSee('Mensagens de clientes')
            ->assertSee('Mensagens automaticas')
            ->assertSee('Produtividade por atendente')
            ->assertSee('Transferencias entre departamentos')
            ->assertSee('Transferencias entre atendentes');
    }

    public function test_reports_can_filter_by_department_attendant_type_and_date_and_show_message_breakdown(): void
    {
        Carbon::setTestNow('2026-06-01 10:00:00');

        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $departmentA = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
        ]);

        $departmentB = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $attendantA = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Ana Financeiro',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $attendantB = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Bruno TI',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Cliente Externo',
            'phone' => '5511988888888',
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

        $ticketConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $departmentB->id,
            'assigned_user_id' => $attendantB->id,
            'requester_user_id' => $admin->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'internal_portal',
            'subject' => 'Projetor da sala 4',
            'last_message' => 'Chamado aberto',
            'last_message_at' => now()->subDays(1),
            'metadata' => [
                'internal_request_type' => 'ticket',
            ],
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $ticketConversation->id,
            'department_id' => $departmentB->id,
            'whatsapp_instance_id' => null,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'sender_user_id' => $admin->id,
            'message_type' => 'text',
            'body' => 'Chamado aberto',
            'status' => 'received',
            'payload' => ['source' => 'internal_portal'],
            'received_at' => now()->subDay(),
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $ticketConversation->id,
            'department_id' => $departmentB->id,
            'whatsapp_instance_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $attendantB->id,
            'message_type' => 'text',
            'body' => 'Estamos analisando.',
            'status' => 'sent_simulated',
            'payload' => ['source' => 'internal_portal'],
            'sent_at' => now()->subDay()->addMinutes(10),
            'created_at' => now()->subDay()->addMinutes(10),
            'updated_at' => now()->subDay()->addMinutes(10),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $ticketConversation->id,
            'department_id' => $departmentB->id,
            'whatsapp_instance_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'message_type' => 'text',
            'body' => 'Mensagem automatica.',
            'status' => 'sent_simulated',
            'payload' => ['source' => 'ticket_status_update'],
            'sent_at' => now()->subDay()->addMinutes(20),
            'created_at' => now()->subDay()->addMinutes(20),
            'updated_at' => now()->subDay()->addMinutes(20),
        ]);

        $externalConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $departmentA->id,
            'assigned_user_id' => $attendantA->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Segunda via do boleto',
            'last_message_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $externalConversation->id,
            'department_id' => $departmentA->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Segunda via do boleto',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/reports?conversation_type=ticket'
            . '&date_from=' . now()->subDays(2)->format('Y-m-d')
            . '&date_to=' . now()->format('Y-m-d')
            . '&department_ids[]=' . $departmentB->id
            . '&attendant_ids[]=' . $attendantB->id);

        $response
            ->assertOk()
            ->assertSee('Projetor da sala 4')
            ->assertDontSee('Segunda via do boleto')
            ->assertSee('Mensagens totais')
            ->assertSee((string) 3)
            ->assertSee('Mensagens de atendentes')
            ->assertSee('Mensagens de clientes')
            ->assertSee('Mensagens automaticas')
            ->assertSee('Bruno TI', false);

        Carbon::setTestNow();
    }

    public function test_reports_page_can_show_api_consumption_metrics_and_history(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Maria Silva',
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
            'last_message' => 'Preciso de suporte no portal.',
            'last_message_at' => now()->subMinutes(20),
        ]);

        ApiUsageLog::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'provider' => 'openai',
            'feature' => 'ai_summary',
            'model' => 'gpt-5-nano',
            'input_tokens' => 1500,
            'output_tokens' => 120,
            'total_tokens' => 1620,
            'estimated_cost_usd' => 0.000123,
            'currency' => 'USD',
        ]);

        $this->actingAs($admin)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Chamadas de API')
            ->assertSee('Custo estimado API')
            ->assertSee('Historico de consumo de API')
            ->assertSee('gpt-5-nano')
            ->assertSee('ai_summary');
    }

    public function test_closed_report_uses_persisted_sla_snapshot_after_department_configuration_changes(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
            'sla_department_first_response_minutes' => 120,
            'sla_attendant_first_response_minutes' => 120,
            'sla_notify_responsible_after_minutes' => 60,
            'sla_notify_attendant_after_minutes' => 30,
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
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Preciso de apoio da secretaria.',
            'last_message_at' => now()->subMinutes(10),
            'closed_at' => now()->subMinutes(10),
            'metadata' => [
                'sla_snapshot' => [
                    'captured_at' => now()->subMinutes(10)->toIso8601String(),
                    'department_id' => $department->id,
                    'department_name' => $department->name,
                    'metrics' => [
                        'department' => [
                            'status' => 'late',
                            'reference_at' => now()->subMinutes(130)->toIso8601String(),
                            'response_at' => now()->subMinutes(5)->toIso8601String(),
                            'deadline_at' => now()->subMinutes(10)->toIso8601String(),
                            'notify_at' => now()->subMinutes(70)->toIso8601String(),
                            'target_minutes' => 120,
                            'notify_after_minutes' => 60,
                            'elapsed_minutes' => 125,
                            'remaining_minutes' => 0,
                        ],
                        'attendant' => [
                            'status' => 'not_configured',
                            'reference_at' => null,
                            'response_at' => null,
                            'deadline_at' => null,
                            'notify_at' => null,
                            'target_minutes' => null,
                            'notify_after_minutes' => null,
                            'elapsed_minutes' => null,
                            'remaining_minutes' => null,
                        ],
                    ],
                ],
            ],
        ]);

        ConversationEvent::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'event_type' => 'conversation.closed',
            'description' => 'Atendimento encerrado.',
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
            'body' => 'Preciso de apoio da secretaria.',
            'status' => 'received',
            'received_at' => now()->subMinutes(130),
        ]);

        $department->forceFill([
            'sla_department_first_response_minutes' => null,
            'sla_attendant_first_response_minutes' => null,
            'sla_notify_responsible_after_minutes' => null,
            'sla_notify_attendant_after_minutes' => null,
        ])->save();

        $this->actingAs($admin)
            ->get('/reports?status=closed')
            ->assertOk()
            ->assertSee('Respondido fora do prazo')
            ->assertSee('2h 5min')
            ->assertDontSee('Configure no departamento');
    }

    public function test_department_manager_can_access_reports_only_for_managed_departments(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $managedDepartment = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
        ]);

        $hiddenDepartment = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $managedDepartment->users()->attach($manager->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Maria Silva',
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

        $visibleConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $managedDepartment->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Negociar parcela',
            'last_message_at' => now(),
        ]);

        $hiddenConversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $hiddenDepartment->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Documento escolar',
            'last_message_at' => now(),
        ]);

        ConversationPayment::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $visibleConversation->id,
            'department_id' => $managedDepartment->id,
            'provider' => 'abacatepay',
            'status' => 'paid',
            'amount' => 2500,
            'currency' => 'BRL',
            'product_name' => 'Taxa Financeiro',
            'unit_amount' => 2500,
            'quantity' => 1,
            'payer_snapshot' => [
                'name' => 'Maria Silva',
            ],
        ]);

        ConversationPayment::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $hiddenConversation->id,
            'department_id' => $hiddenDepartment->id,
            'provider' => 'pagbank',
            'status' => 'paid',
            'amount' => 9900,
            'currency' => 'BRL',
            'product_name' => 'Taxa Secretaria',
            'unit_amount' => 9900,
            'quantity' => 1,
            'payer_snapshot' => [
                'name' => 'Maria Silva',
            ],
        ]);

        $this->actingAs($manager)
            ->get('/reports')
            ->assertOk()
            ->assertSee('Financeiro')
            ->assertDontSee('Secretaria')
            ->assertSee('Taxa Financeiro')
            ->assertDontSee('Taxa Secretaria');
    }

    public function test_admin_can_export_filtered_payment_report_as_xls(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Eventos',
            'slug' => 'eventos',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Joao Pereira',
            'phone' => '5511911111111',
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
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Quero meu ingresso',
            'last_message_at' => now(),
        ]);

        ConversationPayment::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'provider' => 'pagbank',
            'status' => 'paid',
            'amount' => 4590,
            'currency' => 'BRL',
            'product_name' => 'Ingresso Festa',
            'unit_amount' => 4590,
            'quantity' => 1,
            'provider_payment_id' => 'ORDE_123',
            'external_reference' => 'conv-1',
            'payer_snapshot' => [
                'name' => 'Joao Pereira',
                'email' => 'joao@example.test',
                'tax_id' => '12345678900',
                'cellphone' => '5511911111111',
            ],
            'paid_at' => now(),
        ]);

        ConversationPayment::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'provider' => 'abacatepay',
            'status' => 'pending',
            'amount' => 1000,
            'currency' => 'BRL',
            'product_name' => 'Outro Produto',
            'unit_amount' => 1000,
            'quantity' => 1,
            'payer_snapshot' => [
                'name' => 'Outra Pessoa',
            ],
        ]);

        $response = $this->actingAs($admin)
            ->get('/reports/export/payments-xls?payment_statuses[]=paid&payment_providers[]=pagbank');

        $response
            ->assertOk()
            ->assertHeader('content-type', 'application/vnd.ms-excel; charset=UTF-8')
            ->assertSee('Ingresso Festa')
            ->assertSee('Joao Pereira')
            ->assertDontSee('Outro Produto');
    }
}
