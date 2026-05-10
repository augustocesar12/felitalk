<?php

namespace Tests\Feature;

use App\Models\MessageTemplate;
use App\Models\Organization;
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

    public function test_production_starter_seeder_creates_only_admin_and_templates(): void
    {
        $this->seed(ProductionStarterSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'email' => 'admin@portal.local',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->assertGreaterThanOrEqual(6, MessageTemplate::query()->count());
        $this->assertDatabaseHas('message_templates', [
            'system_key' => 'email.password_reset',
            'channel' => MessageTemplate::CHANNEL_EMAIL,
            'is_active' => true,
        ]);
    }
}
