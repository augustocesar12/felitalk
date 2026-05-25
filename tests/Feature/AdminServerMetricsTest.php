<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AdminServerMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_server_metrics_snapshot_includes_presence_metrics_for_current_organization(): void
    {
        config([
            'session.driver' => 'database',
            'session.table' => 'sessions',
        ]);

        $organization = Organization::query()->create([
            'name' => 'Etec Olimpia',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $anotherOrganization = Organization::query()->create([
            'name' => 'Outra organizacao',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $recentAttendant = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendente Recente',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $staleManager = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Gestor Conectado',
            'role' => User::ROLE_MANAGER,
            'is_active' => true,
        ]);

        $inactiveAttendant = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendente Inativo',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => false,
        ]);

        $foreignAttendant = User::factory()->create([
            'organization_id' => $anotherOrganization->id,
            'name' => 'Outro Atendimento',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $now = now();

        DB::table('sessions')->insert([
            [
                'id' => 'recent-first',
                'user_id' => $recentAttendant->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinutes(2)->timestamp,
            ],
            [
                'id' => 'recent-second',
                'user_id' => $recentAttendant->id,
                'ip_address' => '127.0.0.2',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinute()->timestamp,
            ],
            [
                'id' => 'stale-manager',
                'user_id' => $staleManager->id,
                'ip_address' => '127.0.0.3',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinutes(11)->timestamp,
            ],
            [
                'id' => 'inactive-user',
                'user_id' => $inactiveAttendant->id,
                'ip_address' => '127.0.0.4',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinute()->timestamp,
            ],
            [
                'id' => 'other-organization',
                'user_id' => $foreignAttendant->id,
                'ip_address' => '127.0.0.5',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinute()->timestamp,
            ],
            [
                'id' => 'orphan-session',
                'user_id' => null,
                'ip_address' => '127.0.0.6',
                'user_agent' => 'PHPUnit',
                'payload' => 'payload',
                'last_activity' => $now->copy()->subMinute()->timestamp,
            ],
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.server-metrics.snapshot'));

        $response->assertOk()
            ->assertJsonStructure([
                'presence' => [
                    'web_sessions_total',
                    'recently_active_total',
                    'attendants_web_sessions_total',
                    'attendants_recently_active_total',
                    'users' => [
                        '*' => [
                            'id',
                            'name',
                            'role',
                            'is_attendant',
                            'last_activity_at',
                            'has_active_session',
                            'is_recently_active',
                        ],
                    ],
                ],
            ]);

        $presence = $response->json('presence');

        $this->assertSame(2, $presence['web_sessions_total']);
        $this->assertSame(1, $presence['recently_active_total']);
        $this->assertSame(1, $presence['attendants_web_sessions_total']);
        $this->assertSame(1, $presence['attendants_recently_active_total']);
        $this->assertCount(2, $presence['users']);
        $this->assertSame($recentAttendant->id, $presence['users'][0]['id']);
        $this->assertSame('Atendente', $presence['users'][0]['role']);
        $this->assertTrue($presence['users'][0]['has_active_session']);
        $this->assertTrue($presence['users'][0]['is_recently_active']);
        $this->assertSame($staleManager->id, $presence['users'][1]['id']);
        $this->assertFalse($presence['users'][1]['is_recently_active']);
    }

    public function test_server_metrics_page_renders_presence_panel_and_empty_state(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Etec Olimpia',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.server-metrics.index'))
            ->assertOk()
            ->assertSee('Sessoes web ativas')
            ->assertSee('Ativos recentemente')
            ->assertSee('Usuarios conectados')
            ->assertSee('Nenhum usuario conectado no momento');
    }

    public function test_server_metrics_snapshot_supports_file_sessions(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Etec Olimpia',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendente Arquivo',
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $sessionPath = storage_path('framework/testing-sessions');

        File::ensureDirectoryExists($sessionPath);
        File::cleanDirectory($sessionPath);

        config([
            'session.driver' => 'file',
            'session.files' => $sessionPath,
            'session.encrypt' => true,
            'session.serialization' => 'json',
            'session.lifetime' => 120,
        ]);

        $payload = app('encrypter')->encryptString(json_encode([
            'login_web_test' => $attendant->id,
        ], JSON_THROW_ON_ERROR));

        $filePath = $sessionPath . DIRECTORY_SEPARATOR . 'presence-session';
        File::put($filePath, $payload);
        touch($filePath, now()->subMinute()->timestamp);

        $response = $this->actingAs($admin)
            ->getJson(route('admin.server-metrics.snapshot'));

        $response->assertOk();

        $presence = $response->json('presence');

        $this->assertSame(1, $presence['web_sessions_total']);
        $this->assertSame(1, $presence['recently_active_total']);
        $this->assertSame($attendant->id, $presence['users'][0]['id']);
        $this->assertTrue($presence['users'][0]['is_attendant']);
    }
}
