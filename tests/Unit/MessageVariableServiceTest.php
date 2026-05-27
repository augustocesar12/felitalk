<?php

namespace Tests\Unit;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\MessageVariableService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageVariableServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_accepts_custom_variable_aliases_wrapped_in_braces(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'principal',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'custom_message_variables' => "{portal_url} = https://portal.exemplo.com\n{{site_interno}} = intranet",
            ],
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $service = app(MessageVariableService::class);
        $rendered = $service->render(
            'Links: {portal_url} / {{site_interno}} / /portal_url',
            $conversation
        );

        $this->assertSame(
            'Links: https://portal.exemplo.com / intranet / /portal_url',
            $rendered
        );
    }

    public function test_it_renders_departament_placeholder_for_compatibility(): void
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'principal',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $service = app(MessageVariableService::class);

        $this->assertSame(
            'Setor: Coordenacao',
            $service->render('Setor: {departament}', $conversation)
        );

        $this->assertSame(
            'Setor oficial: Coordenacao',
            $service->render('Setor oficial: {department}', $conversation)
        );
    }

    public function test_it_accepts_extra_replacements_even_when_key_is_sent_with_braces(): void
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

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'principal',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $service = app(MessageVariableService::class);

        $this->assertSame(
            'Destino: Secretaria',
            $service->render('Destino: {department}', $conversation, null, ['{department}' => 'Secretaria'])
        );
    }
}
