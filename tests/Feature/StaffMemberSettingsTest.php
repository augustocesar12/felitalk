<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Department;
use App\Models\StaffMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffMemberSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_staff_members(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->post('/settings/staff-members', [
                'name' => 'Carlos Henrique',
                'staff_type' => 'teacher',
                'registration_code' => 'PROF-001',
                'phone' => '5511999990001',
                'email' => 'carlos@etec.test',
                'department_name' => 'Corpo Docente',
                'job_title' => 'Professor',
                'is_active' => '1',
            ])->assertRedirect('/settings/staff-members');

        $staffMember = StaffMember::query()->firstOrFail();

        $this->assertSame('Carlos Henrique', $staffMember->name);
        $this->assertSame('teacher', $staffMember->staff_type);

        $this->actingAs($user)
            ->get('/settings/staff-members')
            ->assertOk()
            ->assertSee('Carlos Henrique');
    }

    public function test_attendant_cannot_access_staff_member_module(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($user)
            ->get('/settings/staff-members')
            ->assertForbidden();
    }

    public function test_department_manager_without_rh_cannot_access_staff_member_module(): void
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
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/settings/staff-members')
            ->assertForbidden();
    }

    public function test_department_manager_from_rh_can_access_staff_member_module(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/settings/staff-members')
            ->assertOk();
    }
}
