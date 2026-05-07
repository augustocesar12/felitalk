<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class SchoolSupportUserSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SchoolSupportBaseSeeder::class);

        $organization = Organization::query()->firstOrCreate(
            ['name' => 'Portal Escolar'],
            [
                'timezone' => 'America/Sao_Paulo',
                'is_active' => true,
            ]
        );

        $departments = $this->resolveDepartments($organization);

        $users = [
            [
                'name' => 'Admin Geral',
                'email' => 'admin@etec.test',
                'role' => User::ROLE_ADMIN,
                'memberships' => [],
            ],
            [
                'name' => 'Gestor Operacional',
                'email' => 'gestor@etec.test',
                'role' => User::ROLE_MANAGER,
                'memberships' => [],
            ],
            [
                'name' => 'Atendente Secretaria',
                'email' => 'secretaria@etec.test',
                'role' => User::ROLE_ATTENDANT,
                'memberships' => [
                    ['department' => 'Secretaria', 'role' => 'attendant'],
                ],
            ],
            [
                'name' => 'Atendente Coordenacao',
                'email' => 'coordenacao@etec.test',
                'role' => User::ROLE_ATTENDANT,
                'memberships' => [
                    ['department' => 'Coordenacao', 'role' => 'attendant'],
                ],
            ],
            [
                'name' => 'Atendente Financeiro',
                'email' => 'financeiro@etec.test',
                'role' => User::ROLE_ATTENDANT,
                'memberships' => [
                    ['department' => 'Financeiro', 'role' => 'attendant'],
                ],
            ],
            [
                'name' => 'Atendente Administrativo',
                'email' => 'administrativo@etec.test',
                'role' => User::ROLE_ATTENDANT,
                'memberships' => [
                    ['department' => 'Administrativo', 'role' => 'attendant'],
                ],
            ],
            [
                'name' => 'Responsavel Coordenacao',
                'email' => 'responsavel.coordenacao@etec.test',
                'role' => User::ROLE_RESPONSIBLE,
                'memberships' => [
                    ['department' => 'Coordenacao', 'role' => 'responsible'],
                ],
            ],
            [
                'name' => 'Responsavel Secretaria',
                'email' => 'responsavel.secretaria@etec.test',
                'role' => User::ROLE_RESPONSIBLE,
                'memberships' => [
                    ['department' => 'Secretaria', 'role' => 'responsible'],
                ],
            ],
            [
                'name' => 'Diretor Escolar',
                'email' => 'direcao@etec.test',
                'role' => User::ROLE_MANAGER,
                'memberships' => [
                    ['department' => 'Direcao', 'role' => 'manager'],
                ],
            ],
            [
                'name' => 'Visualizador',
                'email' => 'viewer@etec.test',
                'role' => User::ROLE_VIEWER,
                'memberships' => [
                    ['department' => 'Secretaria', 'role' => 'viewer'],
                    ['department' => 'Coordenacao', 'role' => 'viewer'],
                ],
            ],
        ];

        foreach ($users as $data) {
            $user = User::query()->updateOrCreate(
                ['email' => $data['email']],
                [
                    'organization_id' => $organization->id,
                    'name' => $data['name'],
                    'password' => Hash::make('password'),
                    'role' => $data['role'],
                    'is_active' => true,
                ]
            );

            $user->departments()->sync($this->buildDepartmentSyncPayload($data['memberships'], $departments, $organization));
        }
    }

    /**
     * @return array<string, Department>
     */
    private function resolveDepartments(Organization $organization): array
    {
        $departmentNames = [
            'Secretaria',
            'Coordenacao',
            'Administrativo',
            'Financeiro',
            'Direcao',
        ];

        $departments = [];

        foreach ($departmentNames as $index => $name) {
            $slug = Str::slug($name);

            $departments[$name] = Department::query()->firstOrCreate(
                [
                    'organization_id' => $organization->id,
                    'slug' => $slug,
                ],
                [
                    'name' => $name,
                    'is_default' => $name === 'Secretaria',
                    'is_active' => true,
                    'sort_order' => $index + 1,
                ]
            );
        }

        return $departments;
    }

    /**
     * @param  array<int, array{department: string, role: string}>  $memberships
     * @param  array<string, Department>  $departments
     * @return array<int, array{organization_id: int, role: string, is_active: bool}>
     */
    private function buildDepartmentSyncPayload(array $memberships, array $departments, Organization $organization): array
    {
        $payload = [];

        foreach ($memberships as $membership) {
            $department = $departments[$membership['department']];

            $payload[$department->id] = [
                'organization_id' => $organization->id,
                'role' => $membership['role'],
                'is_active' => true,
            ];
        }

        return $payload;
    }
}
