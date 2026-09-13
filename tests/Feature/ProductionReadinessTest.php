<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    public function test_database_seeder_creates_only_the_super_admin_from_configuration(): void
    {
        config()->set('initial_setup.super_admin', [
            'name' => 'Super Admin Teste',
            'email' => 'SUPERADMIN@EXAMPLE.COM',
            'password' => 'senha-segura-de-teste',
            'phone' => '5511999999999',
        ]);

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseHas('users', [
            'organization_id' => null,
            'name' => 'Super Admin Teste',
            'email' => 'superadmin@example.com',
            'phone' => '5511999999999',
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
            'is_platform_admin' => true,
        ]);

        $superAdmin = User::query()->sole();

        $this->assertTrue($superAdmin->isSuperAdmin());
        $this->assertNotNull($superAdmin->email_verified_at);
        $this->assertTrue(Hash::check('senha-segura-de-teste', $superAdmin->password));
        $this->assertDatabaseCount('organizations', 0);
        $this->assertDatabaseCount('departments', 0);
        $this->assertDatabaseCount('department_business_hours', 0);
        $this->assertDatabaseCount('message_templates', 0);
        $this->assertDatabaseCount('quick_replies', 0);
    }
}
