<?php

namespace Database\Seeders;

use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\User;
use App\Services\Templates\MessageTemplateService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class ProductionStarterSeeder extends Seeder
{
    public function run(): void
    {
        $organization = Organization::query()->firstOrCreate(
            ['name' => env('STARTER_ORGANIZATION_NAME', 'Minha Organizacao')],
            [
                'timezone' => env('APP_TIMEZONE', 'America/Sao_Paulo'),
                'is_active' => true,
            ]
        );

        User::query()->updateOrCreate(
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

        MessageTemplate::query()->updateOrCreate(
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
    }
}
