<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PagBankWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_pagbank_webhook_is_not_blocked_by_csrf_and_marks_payment_as_paid(): void
    {
        Storage::fake('local');
        $organization = Organization::query()->create([
            'name' => 'ETEC',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'main-instance',
            'base_url' => 'https://example.com',
            'api_key' => 'test-key',
            'phone_number' => '5511999999999',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [],
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_active' => true,
            'payment_enabled' => true,
            'payment_provider' => 'pagbank',
            'payment_settings' => [
                'webhook_secret' => 'etec',
            ],
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_name' => 'Maria Silva',
            'contact_phone' => '5511999999999',
            'status' => 'open',
            'current_department_id' => $department->id,
            'department_id' => $department->id,
        ]);

        $payment = ConversationPayment::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'provider' => 'pagbank',
            'provider_payment_id' => 'ORDE_F6C6AE62-2367-4649-814C-52116BA91CF5',
            'external_reference' => 'conv-466-dept-20-4ru7zmdi',
            'amount' => 2500,
            'status' => 'pending',
            'provider_payload' => [],
        ]);

        $response = $this->postJson('/webhooks/pagbank?secret=etec', [
            'id' => 'ORDE_F6C6AE62-2367-4649-814C-52116BA91CF5',
            'reference_id' => 'conv-466-dept-20-4ru7zmdi',
            'charges' => [[
                'status' => 'PAID',
            ]],
        ]);

        $response->assertOk()
            ->assertJson([
                'ok' => true,
            ]);

        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $homologation = $payment->provider_payload['local_homologation'] ?? [];
        Storage::disk('local')->assertExists($homologation['paid_webhook_request_path']);
        Storage::disk('local')->assertExists($homologation['paid_webhook_response_path']);
        $savedRequest = Storage::disk('local')->get($homologation['paid_webhook_request_path']);
        $savedResponse = Storage::disk('local')->get($homologation['paid_webhook_response_path']);
        $this->assertStringContainsString('"status": "PAID"', $savedRequest);
        $this->assertStringContainsString('secret=[REMOVIDO]', $savedRequest);
        $this->assertStringNotContainsString('secret=etec', $savedRequest);
        $this->assertStringContainsString('"http_status": 200', $savedResponse);
        $this->assertStringContainsString('"ok": true', $savedResponse);
        $this->assertStringContainsString('"payment_status_after_processing": "paid"', $savedResponse);
    }
}
