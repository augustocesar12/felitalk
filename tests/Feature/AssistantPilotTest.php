<?php

namespace Tests\Feature;

use App\Jobs\ProcessAssistantMessage;
use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\AssistantLedger;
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
        config(['app.url' => 'http://localhost']);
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

    public function test_private_multi_company_requires_selection_and_revocation_blocks_actor(): void
    {
        Queue::fake();
        config(['app.url' => 'http://localhost']);
        [$organization, $channel] = $this->fixture();
        $other = Organization::query()->create(['name' => 'Other company', 'is_active' => true,
            'licensing_status' => 'licensed', 'provisioning_status' => 'legacy_provisioned']);
        OrganizationLicense::query()->create(['organization_id' => $other->id, 'status' => 'active', 'credentials' => [], 'erpro_tenant_id' => 'assistant-other',
            'snapshot' => ['valid' => true, 'schema_version' => 2, 'commercial_contract' => ['entitlements' => ['assistant.enabled' => true]]],
            'valid_until' => now()->addDay()]);
        config(['assistant.allowed_organizations' => [$organization->id, $other->id]]);
        $workspace = DB::table('assistant_workspaces')->insertGetId(['organization_id' => $other->id, 'name' => 'Other workspace']);
        DB::table('assistant_configurations')->insert(['organization_id' => $other->id, 'assistant_channel_id' => $channel->id, 'assistant_workspace_id' => $workspace, 'enabled' => true]);
        DB::table('assistant_user_links')->insert(['organization_id' => $other->id, 'assistant_channel_id' => $channel->id, 'sender_jid' => '5511999999999@s.whatsapp.net']);

        $payload = $this->payload($channel);
        $payload['data']['Info']['Chat'] = '5511999999999@s.whatsapp.net';
        $payload['data']['Info']['IsGroup'] = false;
        $endpoint = '/api/webhooks/assistant/'.$channel->public_id;
        $this->postJson($endpoint, $payload)->assertOk();
        $this->assertDatabaseHas('assistant_messages', ['state' => 'choice_required', 'organization_id' => null, 'body' => null]);
        $payload['data']['Info']['ID'] = 'CHOOSE';
        $payload['data']['Message']['conversation'] = 'empresa '.$other->id;
        $this->postJson($endpoint, $payload)->assertOk();
        $payload['data']['Info']['ID'] = 'QUERY';
        $payload['data']['Message']['conversation'] = 'resumo';
        $this->postJson($endpoint, $payload)->assertOk();
        $message = AssistantMessage::query()->where('provider_message_id', 'QUERY')->firstOrFail();
        $this->assertSame((int) $other->id, (int) $message->organization_id);
        $access = app(AssistantAccess::class);
        $this->assertNotNull($access->actor($message, $channel));
        DB::table('assistant_user_links')->where('organization_id', $other->id)->update(['is_active' => false]);
        $this->assertNull($access->actor($message, $channel));
    }

    public function test_ledger_deduplicates_and_keeps_amounts_scoped(): void
    {
        Queue::fake();
        config(['app.url' => 'http://localhost']);
        [$organization, $channel] = $this->fixture();
        $this->postJson('/api/webhooks/assistant/'.$channel->public_id, $this->payload($channel))->assertOk();
        $message = AssistantMessage::query()->firstOrFail();
        $ledger = app(AssistantLedger::class);
        $candidate = ['kind' => 'order', 'subject' => 'Pedro', 'items' => [['flavor' => 'Calabresa', 'quantity' => 2, 'unit_price_cents' => 4000]]];
        $ledger->ingest($message, [$candidate], true);
        $ledger->ingest($message, [$candidate], true);
        $this->assertDatabaseCount('assistant_records', 1);
        $summary = $ledger->summary($organization->id, $message->assistant_workspace_id);
        $this->assertSame(8000, $summary['receivable']);
        $this->assertEquals(2, $summary['quantity']);
        $this->assertSame(0, $ledger->summary($organization->id + 1, $message->assistant_workspace_id)['orders']);
    }

    public function test_history_import_is_idempotent_and_never_runs_the_live_pipeline(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        config(['app.url' => 'http://localhost', 'assistant.auto_post_enabled' => true]);
        [$organization, $channel] = $this->fixture();
        $user = \App\Models\User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin', 'is_active' => true]);
        $workspace = DB::table('assistant_configurations')->where('organization_id', $organization->id)->value('assistant_workspace_id');
        $text = "01/01/2025 08:00 - Maria: Pedido de 2 pizzas\n01/01/2025 08:01 - Maria: conferir #1";
        for ($i = 0; $i < 2; $i++) {
            $path = 'assistant-history/test-'.$i.'.txt';
            \Illuminate\Support\Facades\Storage::disk('local')->put($path, $text);
            $batch = DB::table('assistant_history_imports')->insertGetId([
                'organization_id' => $organization->id, 'assistant_workspace_id' => $workspace,
                'assistant_channel_id' => $channel->id, 'user_id' => $user->id, 'chat_jid' => '120363000000000@g.us',
                'upload_path' => $path, 'state' => 'queued',
            ]);
            $job = new \App\Jobs\ImportAssistantHistory($batch);
            app()->call([$job, 'handle']);
            $this->assertDatabaseHas('assistant_history_imports', ['id' => $batch, 'state' => 'completed']);
        }
        $this->assertDatabaseCount('assistant_messages', 2);
        $message = AssistantMessage::query()->firstOrFail();
        $this->assertEquals('Maria', $message->historical_sender);
        $this->assertEquals('historical', $message->state);
        $this->assertFalse($message->mentions_bot);
        app(\App\Services\Assistant\AssistantTransport::class)->reply($message, 'não enviar');

        $this->assertDatabaseCount('assistant_records', 0);
        $this->assertDatabaseCount('assistant_outbox', 0);
        $this->assertDatabaseCount('conversations', 0);
        Queue::assertNotPushed(ProcessAssistantMessage::class);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_zip_import_marks_unavailable_media_and_never_treats_it_as_verified(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('PHP zip not available.');
        }
        Queue::fake();
        config(['app.url' => 'http://localhost', 'assistant.media_enabled' => false]);
        \Illuminate\Support\Facades\Storage::fake('local');
        [$organization, $channel] = $this->fixture();
        $user = \App\Models\User::factory()->create(['organization_id' => $organization->id, 'role' => 'admin', 'is_active' => true]);
        $workspace = DB::table('assistant_configurations')->where('organization_id', $organization->id)->value('assistant_workspace_id');
        $path = 'history-test.zip';
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($disk->path($path), \ZipArchive::CREATE));
        $zip->addFromString('Conversa.txt', "01/01/2025 08:00 - Maria: comprovante.pdf (arquivo anexado)\n01/01/2025 08:01 - Maria: pago");
        $zip->addFromString('comprovante.pdf', '%PDF-1.4 fake');
        $zip->close();
        $batch = DB::table('assistant_history_imports')->insertGetId([
            'organization_id' => $organization->id, 'assistant_workspace_id' => $workspace,
            'assistant_channel_id' => $channel->id, 'user_id' => $user->id, 'chat_jid' => '120363000000000@g.us',
            'upload_path' => $path, 'state' => 'queued',
        ]);
        app()->call([new \App\Jobs\ImportAssistantHistory($batch), 'handle']);
        $this->assertDatabaseHas('assistant_history_imports', ['id' => $batch, 'state' => 'partial']);
        $this->assertDatabaseHas('assistant_messages', ['assistant_history_import_id' => $batch, 'error_code' => 'history_media_missing']);
        $this->assertDatabaseCount('assistant_messages', 2);
        $this->assertDatabaseCount('assistant_records', 0);
        $this->assertDatabaseCount('assistant_attachments', 0);
        $this->assertDatabaseCount('assistant_outbox', 0);
        $disk->assertMissing($path);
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
