<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\UserBusinessHour;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileAndHelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_access_help_and_profile_pages(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($user)
            ->get('/help')
            ->assertOk()
            ->assertSee('Central de Ajuda')
            ->assertSee('Departamentos e hierarquia')
            ->assertSee('Solicitacoes internas e chamados');

        $this->actingAs($user)
            ->get('/profile')
            ->assertOk()
            ->assertSee('Meu perfil')
            ->assertSee('Horarios de atendimento');
    }

    public function test_user_can_update_own_profile_and_business_hours(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'email' => 'antigo@example.test',
            'phone' => '5511999999999',
        ]);

        $this->actingAs($user)
            ->put('/profile', [
                'name' => 'Atendente Atualizado',
                'email' => 'novo@example.test',
                'phone' => '551188887777',
                'password' => 'novaSenha123',
                'password_confirmation' => 'novaSenha123',
                'business_hours' => [
                    1 => [
                        'is_unavailable' => '0',
                        'intervals' => [
                            ['starts_at' => '07:30', 'ends_at' => '10:00'],
                            ['starts_at' => '13:00', 'ends_at' => '15:30'],
                        ],
                    ],
                    0 => [
                        'is_unavailable' => '1',
                        'intervals' => [],
                    ],
                ],
            ])
            ->assertRedirect('/profile');

        $user->refresh();

        $this->assertSame('Atendente Atualizado', $user->name);
        $this->assertSame('novo@example.test', $user->email);
        $this->assertSame('551188887777', $user->phone);
        $this->assertTrue(password_verify('novaSenha123', $user->password));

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
            'day_of_week' => 0,
            'interval_order' => 1,
            'is_unavailable' => true,
        ]);
    }
}
