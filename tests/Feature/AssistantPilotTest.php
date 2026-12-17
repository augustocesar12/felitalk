<?php

namespace Tests\Feature;

use App\Jobs\ProcessAssistantMessage;
use App\Models\AssistantChannel;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AssistantPilotTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_group_ingestion_is_idempotent_and_does_not_create_attendance(): void
    {
        Queue::fake();
        [$organization, $channel] = $this->fixture();
        $payload = $this->payload($channel);
        $endpoint = '/api/webhooks/assistant/'.$channel->public_id;

        $this->postJson($endpoint, $payload)->assertOk();
        $this->postJson($endpoint, $payload)->assertOk();
        $this->assertDatabaseCount('assistant_messages', 1);
        $this->assertDatabaseHas('assistant_messages', ['organization_id' => $organization->id, 'mentions_bot' => false]);
        $this->assertDatabaseCount('conversations', 0);
        Queue::assertPushed(ProcessAssistantMessage::class);

        $payload['data']['Info']['ID'] = 'OTHER';
        $payload['data']['Info']['Chat'] = '120363111111111@g.us';
        $this->postJson($endpoint, $payload)->assertOk();
        $payload['data']['Info']['Chat'] = '120363000000000@g.us';
        $payload['data']['Info']['IsFromMe'] = true;
        $this->postJson($endpoint, $payload)->assertOk();
        $this->assertDatabaseCount('assistant_messages', 1);

        config(['assistant.enabled' => false]);
        $payload['data']['Info']['IsFromMe'] = false;
        $this->postJson($endpoint, $payload)->assertOk();
        $this->assertDatabaseCount('assistant_messages', 1);
    }

    public function test_unknown_sender_and_bad_token_cannot_ingest(): void
    {
        Queue::fake();
        [, $channel] = $this->fixture();
        $payload = $this->payload($channel);
        $endpoint = '/api/webhooks/assistant/'.$channel->public_id;
        $payload['instanceToken'] = 'bad';
        $this->postJson($endpoint, $payload)->assertUnauthorized();
        $payload['instanceToken'] = 'test-token';
        $payload['data']['Info']['Sender'] = '5511777777777@s.whatsapp.net';
        $this->postJson($endpoint, $payload)->assertOk();
        $this->assertDatabaseCount('assistant_messages', 0);
    }

    private function fixture(): array
    {
        $organization = Organization::query()->create(['name' => 'Assistant test', 'is_active' => true,
            'licensing_status' => 'licensed', 'provisioning_status' => 'legacy_provisioned']);
        OrganizationLicense::query()->create(['organization_id' => $organization->id, 'status' => 'active', 'credentials' => [], 'erpro_tenant_id' => 'assistant-test',
            'snapshot' => ['valid' => true, 'schema_version' => 2, 'commercial_contract' => ['entitlements' => ['assistant.enabled' => true]]],
            'valid_until' => now()->addDay()]);
        config(['assistant.enabled' => true, 'assistant.processing_enabled' => true, 'assistant.allowed_organizations' => [$organization->id]]);
        $channel = AssistantChannel::query()->create(['public_id' => (string) Str::uuid(), 'name' => 'central-test', 'mode' => 'shared',
            'remote_instance_id' => 'test-remote', 'provider_token' => 'test-token', 'bot_jid' => '5511888888888@s.whatsapp.net', 'status' => 'connected', 'is_active' => true]);
        $workspace = DB::table('assistant_workspaces')->insertGetId(['organization_id' => $organization->id, 'name' => 'Pizza']);
        DB::table('assistant_configurations')->insert(['organization_id' => $organization->id, 'assistant_channel_id' => $channel->id, 'assistant_workspace_id' => $workspace, 'enabled' => true]);
        DB::table('assistant_groups')->insert(['organization_id' => $organization->id, 'assistant_channel_id' => $channel->id, 'chat_jid' => '120363000000000@g.us']);
        DB::table('assistant_user_links')->insert(['organization_id' => $organization->id, 'assistant_channel_id' => $channel->id, 'sender_jid' => '5511999999999@s.whatsapp.net']);

        return [$organization, $channel];
    }

    private function payload(AssistantChannel $channel): array
    {
        return ['event' => 'Message', 'instanceId' => $channel->remote_instance_id, 'instanceToken' => 'test-token', 'data' => [
            'Info' => ['ID' => 'ABC', 'Chat' => '120363000000000@g.us', 'Sender' => '5511999999999@s.whatsapp.net', 'IsFromMe' => false, 'IsGroup' => true],
            'Message' => ['conversation' => 'Pedro pediu 2 pizzas a R$ 40'],
        ]];
    }
}
