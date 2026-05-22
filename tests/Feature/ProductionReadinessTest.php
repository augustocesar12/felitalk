<?php

namespace Tests\Feature;

use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\QuickReply;
use App\Models\User;
use Database\Seeders\ProductionStarterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_can_access_server_metrics_page(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->get('/admin/server-metrics')
            ->assertForbidden();

        $this->actingAs($admin)
            ->get('/admin/server-metrics')
            ->assertOk()
            ->assertSee('Metricas do servidor')
            ->assertSee('Processamento')
            ->assertSee('Memoria RAM')
            ->assertSee('Armazenamento')
            ->assertSee('Historico dos ultimos minutos');
    }

    public function test_production_starter_seeder_creates_admin_departments_templates_and_quick_reply(): void
    {
        $this->seed(ProductionStarterSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'email' => 'admin@portal.local',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $organization = Organization::query()->firstOrFail();

        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'is_default' => true,
            'is_public_entry' => true,
        ]);
        $this->assertDatabaseHas('departments', [
            'organization_id' => $organization->id,
            'name' => 'Solicitacoes internas',
            'is_internal_entry' => true,
            'is_ticket_department' => true,
        ]);
        $this->assertSame(21, \App\Models\DepartmentBusinessHour::query()->count());

        $this->assertGreaterThanOrEqual(6, MessageTemplate::query()->count());
        $this->assertDatabaseHas('message_templates', [
            'system_key' => 'email.password_reset',
            'channel' => MessageTemplate::CHANNEL_EMAIL,
            'is_active' => true,
        ]);

        $this->assertSame(1, QuickReply::query()->count());
        $this->assertDatabaseHas('quick_replies', [
            'organization_id' => $organization->id,
            'title' => 'Acolhimento inicial',
            'is_active' => true,
        ]);
    }
}
