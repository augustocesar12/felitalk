<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            ->assertSee('Chamados e tickets');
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
            ->assertSee('Chamados e tickets');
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
                'body' => 'Meu notebook esta sem acesso a rede interna.',
            ])
            ->assertRedirect();

        $ticket = Conversation::query()
            ->where('origin', 'internal_portal')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('ticket', $ticket->metadata['internal_request_type'] ?? null);

        $this->actingAs($ticketUser)
            ->get('/tickets')
            ->assertOk()
            ->assertSee('Notebook sem acesso');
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
}
