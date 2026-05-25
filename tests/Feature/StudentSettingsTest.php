<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_can_list_create_and_update_students(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_MANAGER,
        ]);

        $this->actingAs($manager)
            ->get('/settings/students')
            ->assertOk()
            ->assertSee('Alunos')
            ->assertSee('Novo aluno');

        $this->actingAs($manager)
            ->post('/settings/students', [
                'name' => 'Gabriel Souza',
                'registration_code' => 'MAT-2026-001',
                'phone' => '5511999988776',
                'email' => 'gabriel@example.test',
                'document' => '123.456.789-00',
                'contact_type' => 'student',
                'relationship' => 'student',
                'notes' => 'Aluno com dados completos.',
                'is_active' => '1',
            ])
            ->assertRedirect('/settings/students');

        $student = Student::query()->where('name', 'Gabriel Souza')->firstOrFail();

        $this->assertSame('MAT-2026-001', $student->registration_code);
        $this->assertSame('5511999988776', $student->phone);
        $this->assertSame('gabriel@example.test', $student->email);
        $this->assertSame('123.456.789-00', $student->document);
        $this->assertSame('student', $student->contact_type);
        $this->assertSame('student', $student->relationship);
        $this->assertSame('Aluno com dados completos.', $student->notes);
        $this->assertTrue($student->is_active);

        $this->actingAs($manager)
            ->put("/settings/students/{$student->id}", [
                'name' => 'Gabriel Souza Atualizado',
                'registration_code' => 'MAT-2026-002',
                'phone' => '5511999988777',
                'email' => 'gabriel.atualizado@example.test',
                'document' => '987.654.321-00',
                'contact_type' => 'candidate',
                'relationship' => 'candidato',
                'notes' => 'Virou candidato em novo processo.',
                'is_active' => '0',
            ])
            ->assertRedirect('/settings/students');

        $student->refresh();

        $this->assertSame('Gabriel Souza Atualizado', $student->name);
        $this->assertSame('MAT-2026-002', $student->registration_code);
        $this->assertSame('5511999988777', $student->phone);
        $this->assertSame('gabriel.atualizado@example.test', $student->email);
        $this->assertSame('987.654.321-00', $student->document);
        $this->assertSame('candidate', $student->contact_type);
        $this->assertSame('candidato', $student->relationship);
        $this->assertSame('Virou candidato em novo processo.', $student->notes);
        $this->assertFalse($student->is_active);
    }

    public function test_attendant_cannot_access_student_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $attendant = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($attendant)
            ->get('/settings/students')
            ->assertForbidden();
    }

    public function test_department_manager_can_access_student_settings(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Empresa Base',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_active' => true,
        ]);

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($manager->id, [
            'organization_id' => $organization->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($manager)
            ->get('/settings/students')
            ->assertOk();
    }
}
