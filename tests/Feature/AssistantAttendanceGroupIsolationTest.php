<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AssistantAttendanceGroupIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_group_chat_is_blocked_even_with_individual_sender_and_false_or_missing_flag(): void
    {
        config(['services.evolution_go.webhook_secret' => 'test-webhook-secret']);
        $organization = Organization::query()->create(['name' => 'Attendance group test', 'is_active' => true]);
        WhatsappInstance::query()->create(['organization_id' => $organization->id,
            'name' => 'School', 'provider' => 'evolution_go', 'instance_key' => 'school-main',
            'base_url' => 'https://evolution.example.test', 'api_key' => 'secret', 'status' => 'connected', 'is_active' => true]);
        Http::fake();

        $legacy = ['instance' => 'school-main', 'data' => ['key' => ['id' => 'LEGACY-GROUP', 'remoteJid' => '120363123456789@g.us'], 'message' => ['conversation' => 'Olá']]];
        $legacy['data']['key']['participant'] = '5511999999999@s.whatsapp.net';
        $legacy['data']['isGroup'] = false;
        $this->postJson('/webhooks/evolution-go', $legacy, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk()->assertJsonPath('reason', 'group');

        $native = ['event' => 'Message', 'instance' => 'school-main', 'data' => [
            'Info' => ['ID' => 'GROUP-NATIVE', 'Chat' => '120363123456789@g.us', 'Sender' => '5511999999999@s.whatsapp.net',
                'IsFromMe' => false, 'IsGroup' => false],
            'Message' => ['conversation' => 'Quero agendar'],
        ]];
        $this->postJson('/webhooks/evolution-go', $native, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk()->assertJsonPath('reason', 'group');
        unset($native['data']['Info']['IsGroup']);
        $this->postJson('/webhooks/evolution-go', $native, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk()->assertJsonPath('reason', 'group');
        $native['event'] = 'messages.update';
        $this->postJson('/webhooks/evolution-go', $native, ['X-Webhook-Secret' => 'test-webhook-secret'])->assertOk()->assertJsonPath('reason', 'group');

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        Http::assertNothingSent();
    }
}
