<?php

namespace Database\Seeders;

use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\QuickReply;
use App\Models\User;
use App\Services\Templates\MessageTemplateService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ProductionStarterSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->firstOrCreate(
            ['name' => env('STARTER_ORGANIZATION_NAME', 'Minha Organizacao')],
            [
                'legal_name' => env('STARTER_ORGANIZATION_LEGAL_NAME'),
                'document' => env('STARTER_ORGANIZATION_DOCUMENT'),
                'email' => env('STARTER_ORGANIZATION_EMAIL'),
                'phone' => env('STARTER_ORGANIZATION_PHONE'),
                'timezone' => env('APP_TIMEZONE', 'America/Sao_Paulo'),
                'settings' => [
                    'website' => env('STARTER_ORGANIZATION_WEBSITE'),
                ],
                'is_active' => true,
            ]
        );

        $admin = User::query()->updateOrCreate(
            ['email' => env('STARTER_ADMIN_EMAIL', 'admin@portal.local')],
            [
                'organization_id' => $organization->id,
                'name' => env('STARTER_ADMIN_NAME', 'Administrador'),
                'phone' => env('STARTER_ADMIN_PHONE'),
                'password' => Hash::make(env('STARTER_ADMIN_PASSWORD', 'ChangeMe123!')),
                'role' => User::ROLE_ADMIN,
                'is_active' => true,
            ]
        );

        $departments = [
            [
                'name' => env('STARTER_DEFAULT_DEPARTMENT_NAME', 'Secretaria'),
                'description' => 'Departamento padrao para novos atendimentos recebidos pelo WhatsApp.',
                'is_default' => true,
                'is_public_entry' => true,
                'is_internal_entry' => false,
                'is_ticket_department' => false,
                'sort_order' => 1,
            ],
            [
                'name' => env('STARTER_SECONDARY_DEPARTMENT_NAME', 'Financeiro'),
                'description' => 'Departamento para duvidas de cobranca, boletos e pagamentos.',
                'is_default' => false,
                'is_public_entry' => true,
                'is_internal_entry' => false,
                'is_ticket_department' => false,
                'sort_order' => 2,
            ],
            [
                'name' => env('STARTER_INTERNAL_DEPARTMENT_NAME', 'Solicitacoes internas'),
                'description' => 'Fila interna para tickets e solicitacoes abertas pelo portal.',
                'is_default' => false,
                'is_public_entry' => false,
                'is_internal_entry' => true,
                'is_ticket_department' => true,
                'sort_order' => 90,
            ],
        ];

        foreach ($departments as $departmentData) {
            $department = Department::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'slug' => Str::slug($departmentData['name']),
                ],
                $departmentData + [
                    'organization_id' => $organization->id,
                    'is_active' => true,
                ]
            );

            $this->seedDepartmentBusinessHours($organization->id, $department->id);
        }

        foreach (MessageTemplateService::systemTemplateCatalog() as $systemKey => $template) {
            MessageTemplate::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'channel' => $template['channel'],
                    'system_key' => $systemKey,
                ],
                [
                    'name' => $template['name'],
                    'category' => $template['category'] ?? 'Sistema',
                    'subject' => $template['subject'] ?? null,
                    'body' => $template['body'],
                    'is_active' => true,
                    'sort_order' => 100,
                ]
            );
        }

        $manualWhatsappTemplate = MessageTemplate::query()->updateOrCreate(
            [
                'organization_id' => $organization->id,
                'channel' => MessageTemplate::CHANNEL_WHATSAPP,
                'system_key' => null,
                'name' => 'Resposta rapida - acolhimento',
            ],
            [
                'category' => 'Atendimento',
                'subject' => null,
                'body' => "Ola, {{contact_name}}! Recebemos sua mensagem e vamos te ajudar por aqui.\n\nPode me passar mais detalhes sobre sua solicitacao?",
                'is_active' => true,
                'sort_order' => 10,
            ]
        );

        $defaultDepartment = Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_default', true)
            ->first();

        if ($defaultDepartment) {
            QuickReply::query()->updateOrCreate(
                [
                    'organization_id' => $organization->id,
                    'department_id' => $defaultDepartment->id,
                    'title' => 'Acolhimento inicial',
                ],
                [
                    'body' => $manualWhatsappTemplate->body,
                    'is_active' => true,
                    'created_by' => $admin->id,
                ]
            );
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
                    'interval_order' => 1,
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
