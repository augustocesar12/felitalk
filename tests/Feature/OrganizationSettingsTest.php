<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_renders_organization_settings_form(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/settings/organization')
            ->assertOk()
            ->assertSee('Dados da empresa')
            ->assertSee('Nome da empresa')
            ->assertSee('Histórico do atendimento entre departamentos')
            ->assertSee('/site', false);
    }

    public function test_conversation_sidebar_settings_shortcut_has_a_real_destination(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base', 'timezone' => 'America/Sao_Paulo', 'is_active' => true,
        ]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/conversations')->assertOk()
            ->assertSee('sidebar-settings-shortcut', false)
            ->assertSee('aria-label="Abrir configurações"', false)
            ->assertSee('href="'.route('settings.organization.edit').'"', false);
    }

    public function test_it_updates_organization_profile_and_website_setting(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->put('/settings/organization', [
                'name' => 'Empresa Atualizada',
                'legal_name' => 'Empresa Atualizada LTDA',
                'document' => '12.345.678/0001-99',
                'email' => 'contato@empresa.test',
                'phone' => '5511999999999',
                'timezone' => 'America/Sao_Paulo',
                'website' => 'https://empresa.test',
            ])
            ->assertRedirect('/settings/organization');

        $organization->refresh();

        $this->assertSame('Empresa Atualizada', $organization->name);
        $this->assertSame('Empresa Atualizada LTDA', $organization->legal_name);
        $this->assertSame('12.345.678/0001-99', $organization->document);
        $this->assertSame('contato@empresa.test', $organization->email);
        $this->assertSame('5511999999999', $organization->phone);
        $this->assertSame('https://empresa.test', $organization->settings['website']);
    }

    public function test_history_setting_is_opt_in_validated_and_preserved_when_omitted(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
            'settings' => ['unrelated_setting' => 'keep'],
        ]);
        $admin = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ADMIN]);
        $data = ['name' => $organization->name, 'timezone' => $organization->timezone];
        $this->actingAs($admin)->put('/settings/organization', $data + ['share_current_conversation_history' => '1'])
            ->assertRedirect('/settings/organization');
        $this->assertTrue($organization->fresh()->settings['share_current_conversation_history']);
        $this->assertSame('keep', $organization->fresh()->settings['unrelated_setting']);
        $this->put('/settings/organization', $data)->assertRedirect('/settings/organization');
        $this->assertTrue($organization->fresh()->settings['share_current_conversation_history']);
        $this->putJson('/settings/organization', $data + ['share_current_conversation_history' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('share_current_conversation_history');
        $this->put('/settings/organization', $data + ['share_current_conversation_history' => '0'])
            ->assertRedirect('/settings/organization');
        $this->assertFalse($organization->fresh()->settings['share_current_conversation_history']);

        $attendant = User::factory()->create(['organization_id' => $organization->id, 'role' => User::ROLE_ATTENDANT]);
        $this->actingAs($attendant)->put('/settings/organization', $data + ['share_current_conversation_history' => '1'])
            ->assertForbidden();
        $this->assertFalse($organization->fresh()->settings['share_current_conversation_history']);
    }

    public function test_manager_can_access_organization_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($user)
            ->get('/settings/organization')
            ->assertOk()
            ->assertSee('Dados da empresa');

        $this->actingAs($user)
            ->put('/settings/organization', [
                'name' => 'Empresa Gerenciada',
                'timezone' => 'America/Sao_Paulo',
            ])
            ->assertRedirect('/settings/organization');
    }

    public function test_attendant_cannot_access_organization_settings(): void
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
            ->get('/settings/organization')
            ->assertForbidden();

        $this->actingAs($user)
            ->put('/settings/organization', [
                'name' => 'Empresa Atualizada',
                'timezone' => 'America/Sao_Paulo',
            ])
            ->assertForbidden();
    }
}
