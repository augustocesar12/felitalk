<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\Organization;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class SchoolSupportBaseSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->firstOrCreate(
            ['name' => 'Portal Escolar'],
            [
                'timezone' => 'America/Sao_Paulo',
                'is_active' => true,
            ]
        );

        $departments = [
            'Secretaria',
            'Coordenacao',
            'Administrativo',
            'Financeiro',
            'Direcao',
            'Comercial / Matriculas',
            'Pedagogico',
            'Suporte',
        ];

        foreach ($departments as $index => $name) {
            $department = Department::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'slug' => Str::slug($name),
                ],
                [
                    'name' => $name,
                    'is_default' => $name === 'Secretaria',
                    'is_active' => true,
                    'sort_order' => $index + 1,
                ]
            );

            $this->seedDepartmentBusinessHours($organization->id, $department->id);
        }
    }

    private function seedDepartmentBusinessHours(int $organizationId, int $departmentId): void
    {
        for ($dayOfWeek = 0; $dayOfWeek <= 6; $dayOfWeek++) {
            $isWeekend = in_array($dayOfWeek, [0, 6], true);

            DepartmentBusinessHour::query()->updateOrCreate(
                [
                    'department_id' => $departmentId,
                    'day_of_week' => $dayOfWeek,
                ],
                [
                    'organization_id' => $organizationId,
                    'opens_at' => $isWeekend ? null : '08:00',
                    'closes_at' => $isWeekend ? null : '18:00',
                    'is_closed' => $isWeekend,
                ]
            );
        }
    }
}
