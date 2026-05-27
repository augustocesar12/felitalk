<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketModuleTest extends TestCase
{
    use RefreshDatabase;

    private function createOrganization(): Organization
    {
        return Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
    }

    public function test_admin_can_access_ticket_module(): void
    {
        $organization = $this->createOrganization();
        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/tickets')
            ->assertOk()
            ->assertSee('Central de chamados');
    }

    public function test_user_from_ticket_department_can_access_ticket_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/tickets')
            ->assertOk()
            ->assertSee('Central de chamados');
    }

    public function test_user_outside_ticket_departments_cannot_access_ticket_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
            'is_ticket_department' => false,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/tickets')
            ->assertForbidden();
    }

    public function test_ticket_creation_accepts_ticket_departments_and_appears_in_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Suporte',
            'slug' => 'suporte',
            'is_active' => true,
            'is_ticket_department' => true,
            'is_internal_entry' => false,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Solicitante Interno',
        ]);

        $ticketUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Atendente Suporte',
        ]);

        $department->users()->attach($ticketUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'ticket',
                'department_id' => $department->id,
                'subject' => 'Notebook sem acesso',
                'priority' => 'high',
                'ticket_location' => 'Laboratorio 1',
                'ticket_equipment' => 'L232-01-01',
                'body' => 'Meu notebook esta sem acesso a rede interna.',
            ])
            ->assertRedirect();

        $ticket = Conversation::query()
            ->where('origin', 'internal_portal')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('ticket', $ticket->metadata['internal_request_type'] ?? null);
        $this->assertSame('Laboratorio 1', $ticket->metadata['internal_ticket_location'] ?? null);
        $this->assertSame('L232-01-01', $ticket->metadata['internal_ticket_equipment'] ?? null);
        $this->assertSame('Meu notebook esta sem acesso a rede interna.', $ticket->metadata['internal_ticket_details'] ?? null);

        $this->actingAs($ticketUser)
            ->get('/tickets')
            ->assertOk()
            ->assertSee('Notebook sem acesso');
    }

    public function test_ticket_creation_requires_location_field(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Suporte',
            'slug' => 'suporte',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($requester)
            ->from('/internal-requests/create')
            ->post('/internal-requests', [
                'request_type' => 'ticket',
                'department_id' => $department->id,
                'subject' => 'Desktop sem rede',
                'priority' => 'normal',
                'ticket_location' => '',
                'ticket_equipment' => 'L232-01-01',
                'body' => 'Sem conectividade na bancada.',
            ])
            ->assertRedirect('/internal-requests/create')
            ->assertSessionHasErrors('ticket_environment');
    }

    public function test_ticket_creation_can_link_existing_contact(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Suporte',
            'slug' => 'suporte',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Patricia Souza',
            'phone' => '5511999998888',
            'email' => 'patricia@example.test',
            'contact_type' => 'parent',
            'is_active' => true,
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'ticket',
                'department_id' => $department->id,
                'subject' => 'Teclado quebrado',
                'priority' => 'normal',
                'contact_id' => $contact->id,
                'ticket_environment' => 'Laboratorio de Informatica 2',
                'ticket_room' => 'Sala 08',
                'ticket_equipment' => 'L232-01-01',
                'body' => 'O teclado esta com fio rompido.',
            ])
            ->assertRedirect();

        $ticket = Conversation::query()->latest('id')->firstOrFail();

        $this->assertSame($contact->id, $ticket->contact_id);
        $this->assertSame('Patricia Souza', $ticket->ticketCustomerName());
        $this->assertSame('Laboratorio de Informatica 2', $ticket->metadata['internal_ticket_environment'] ?? null);
        $this->assertSame('Sala 08', $ticket->metadata['internal_ticket_room'] ?? null);
    }

    public function test_ticket_creation_can_create_contact_from_manual_customer_phone(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'ticket',
                'department_id' => $department->id,
                'subject' => 'Monitor apagado',
                'priority' => 'high',
                'customer_name' => 'Aluno Lucas',
                'customer_phone' => '11977776666',
                'customer_email' => 'lucas@example.test',
                'ticket_environment' => 'Laboratorio 3',
                'ticket_room' => 'Bancada 12',
                'ticket_equipment' => 'MON-12',
                'body' => 'Monitor nao liga desde a primeira aula.',
            ])
            ->assertRedirect();

        $contact = Contact::query()->where('phone', '5511977776666')->firstOrFail();
        $ticket = Conversation::query()->latest('id')->firstOrFail();

        $this->assertSame('Aluno Lucas', $contact->name);
        $this->assertSame($contact->id, $ticket->contact_id);
        $this->assertSame('Aluno Lucas', $ticket->metadata['ticket_customer_name'] ?? null);
        $this->assertSame('5511977776666', $ticket->metadata['ticket_customer_phone'] ?? null);
    }

    public function test_regular_internal_request_does_not_appear_in_ticket_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
            'is_internal_entry' => true,
            'is_ticket_department' => true,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $departmentUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($departmentUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($requester)
            ->post('/internal-requests', [
                'request_type' => 'request',
                'department_id' => $department->id,
                'subject' => 'Declaracao funcional',
                'priority' => 'normal',
                'body' => 'Preciso de uma declaracao simples.',
            ])
            ->assertRedirect();

        $this->actingAs($departmentUser)
            ->get('/tickets')
            ->assertOk()
            ->assertViewHas('tickets', fn ($tickets) => $tickets->doesntContain(
                fn ($ticket) => $ticket->subject === 'Declaracao funcional'
            ));
    }

    public function test_ticket_operator_can_update_ticket_status(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $ticket = Conversation::query()->create([
            'organization_id' => $organization->id,
            'current_department_id' => $department->id,
            'requester_user_id' => $user->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Monitor sem video',
            'origin' => 'internal_portal',
            'metadata' => [
                'internal_request_type' => 'ticket',
            ],
        ]);

        $this->actingAs($user)
            ->post(route('tickets.status', $ticket), [
                'status' => 'analysis',
                'note' => 'Verificando conexoes e adaptadores.',
            ])
            ->assertRedirect(route('tickets.show', $ticket));

        $ticket->refresh();

        $this->assertSame('analysis', $ticket->status);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $ticket->id,
            'event_type' => 'ticket.status_changed',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $ticket->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'status' => 'sent_simulated',
        ]);
    }

    public function test_ticket_status_update_sends_whatsapp_notification_to_customer_when_instance_is_active(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Escola Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'school-main',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Augusto Cesar',
            'phone' => '5511999998888',
            'contact_type' => 'employee',
        ]);

        $ticket = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Monitor sem video',
            'origin' => 'whatsapp',
            'metadata' => [
                'internal_request_type' => 'ticket',
            ],
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'STATUS-UPDATE-001'],
            ]),
        ]);

        $this->actingAs($user)
            ->post(route('tickets.status', $ticket), [
                'status' => 'open',
                'note' => 'Atendimento iniciado pela equipe de TI.',
            ])
            ->assertRedirect(route('tickets.show', $ticket));

        Http::assertSent(function ($request) {
            $data = $request->data();

            return $request->url() === 'https://evolution.example.test/message/sendText/school-main'
                && ($data['number'] ?? null) === '5511999998888'
                && str_contains((string) ($data['text'] ?? ''), 'Atualizacao do chamado')
                && str_contains((string) ($data['text'] ?? ''), 'Atendimento iniciado pela equipe de TI.');
        });

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $ticket->id,
            'event_type' => 'ticket.status_customer_notified',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $ticket->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'status' => 'sent',
        ]);
    }

    public function test_ticket_operator_can_consume_inventory_from_ticket(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $ticket = Conversation::query()->create([
            'organization_id' => $organization->id,
            'current_department_id' => $department->id,
            'requester_user_id' => $user->id,
            'status' => 'open',
            'priority' => 'normal',
            'subject' => 'Troca de teclado',
            'origin' => 'internal_portal',
            'metadata' => [
                'internal_request_type' => 'ticket',
            ],
        ]);

        $item = InventoryItem::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Teclado USB',
            'unit' => 'un',
            'current_stock' => 5,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->post(route('tickets.inventory-consumption', $ticket), [
                'inventory_item_id' => $item->id,
                'quantity' => 1,
                'notes' => 'Troca realizada na sala 8.',
            ])
            ->assertRedirect(route('tickets.show', $ticket));

        $item->refresh();

        $this->assertSame(4, $item->current_stock);
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $item->id,
            'conversation_id' => $ticket->id,
            'type' => InventoryMovement::TYPE_OUT,
            'quantity' => 1,
            'stock_before' => 5,
            'stock_after' => 4,
        ]);
    }

    public function test_ticket_department_user_can_access_inventory_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('Inventario tecnico');
    }

    public function test_inventory_page_shows_warning_when_inventory_tables_are_missing(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_items');

        $this->actingAs($user)
            ->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('O modulo de inventario ainda nao foi criado neste banco.');
    }

    public function test_whatsapp_origin_ticket_appears_in_ticket_module(): void
    {
        $organization = $this->createOrganization();
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        Conversation::query()->create([
            'organization_id' => $organization->id,
            'current_department_id' => $department->id,
            'requester_user_id' => $user->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Teclado quebrado no laboratorio',
            'origin' => 'whatsapp',
            'last_message' => 'O teclado esta quebrado.',
            'last_message_at' => now(),
            'metadata' => [
                'internal_request_type' => 'ticket',
                'internal_ticket_location' => 'Laboratorio 2 maquina 20',
                'internal_ticket_details' => 'O teclado esta quebrado.',
            ],
        ]);

        $this->actingAs($user)
            ->get('/tickets')
            ->assertOk()
            ->assertSee('Teclado quebrado no laboratorio');
    }
}
