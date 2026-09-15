<?php

namespace Tests\Feature;

use App\Events\ConversationChanged;
use App\Jobs\RecordWorkerHeartbeat;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Services\Realtime\ConversationChangeRecorder;
use App\Services\Realtime\RealtimeLatencyReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class Phase2RealtimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_change_feed_reconciles_only_visible_tenant_conversations(): void
    {
        Event::fake([ConversationChanged::class]);
        [$organization, $user, $department, $conversation] = $this->fixture();
        $otherOrganization = Organization::query()->create([
            'name' => 'Other', 'timezone' => 'America/Sao_Paulo', 'is_active' => true,
        ]);
        $otherUser = User::factory()->create([
            'organization_id' => $otherOrganization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);

        $change = app(ConversationChangeRecorder::class)->recordConversation($conversation, 'conversation.assigned');

        $this->actingAs($user)
            ->getJson(route('conversations.sync', ['cursor' => 0]))
            ->assertOk()
            ->assertJsonPath('cursor', $change->id)
            ->assertJsonPath('conversations.0.id', $conversation->id)
            ->assertJsonPath('changes.0.change', 'conversation.assigned');

        $this->actingAs($otherUser)
            ->getJson(route('conversations.sync', ['cursor' => 0]))
            ->assertOk()
            ->assertExactJson(['cursor' => 0, 'changes' => []]);
    }

    public function test_sync_respects_active_filter_and_returns_removed_identifier(): void
    {
        Event::fake([ConversationChanged::class]);
        [$organization, $user, $department, $conversation] = $this->fixture();
        app(ConversationChangeRecorder::class)->recordConversation($conversation);

        $this->actingAs($user)
            ->getJson(route('conversations.sync', ['cursor' => 0, 'filter' => 'closed']))
            ->assertOk()
            ->assertJsonCount(0, 'conversations')
            ->assertJsonPath('removed.0', $conversation->id);
    }

    public function test_conversation_history_uses_cursor_pagination_and_initial_page_is_bounded(): void
    {
        Event::fake([ConversationChanged::class]);
        [$organization, $user, $department, $conversation] = $this->fixture();

        foreach (range(1, 65) as $index) {
            $message = new ConversationMessage([
                'organization_id' => $organization->id,
                'conversation_id' => $conversation->id,
                'department_id' => $department->id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'message_type' => 'text',
                'body' => 'Message '.$index,
                'status' => 'received',
                'received_at' => now()->addSeconds($index),
            ]);
            $message->saveQuietly();
        }

        $page = $this->actingAs($user)->get(route('conversations.show', $conversation));
        $page->assertOk()->assertSee('Carregar mensagens anteriores');
        $page->assertViewHas('visibleMessages', fn ($messages) => $messages->count() === 50);

        $firstRenderedId = ConversationMessage::query()->orderByDesc('id')->limit(50)->get()->last()->id;
        $this->actingAs($user)
            ->getJson(route('conversations.messages.history', [
                'conversation' => $conversation,
                'before_id' => $firstRenderedId,
                'limit' => 20,
            ]))
            ->assertOk()
            ->assertJsonCount(15, 'messages')
            ->assertJsonPath('has_more', false);
    }

    public function test_client_telemetry_rejects_cross_tenant_conversation(): void
    {
        [$organization, $user, $department, $conversation] = $this->fixture();
        $otherOrganization = Organization::query()->create([
            'name' => 'Other', 'timezone' => 'America/Sao_Paulo', 'is_active' => true,
        ]);
        $otherUser = User::factory()->create([
            'organization_id' => $otherOrganization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);

        $this->actingAs($otherUser)->postJson(route('realtime.telemetry'), [
            'conversation_id' => $conversation->id,
            'client_received_at' => now()->toISOString(),
            'ui_rendered_at' => now()->toISOString(),
            'transport' => 'websocket',
        ])->assertNotFound();
    }

    public function test_latency_report_and_worker_heartbeat_are_observable(): void
    {
        Event::fake([ConversationChanged::class]);
        [$organization, $user, $department, $conversation] = $this->fixture();
        $change = app(ConversationChangeRecorder::class)->record(
            $organization->id,
            $conversation->id,
            99,
            'message.created',
            [
                'provider_received_at' => now()->subMilliseconds(80)->toISOString(),
                'webhook_received_at' => now()->subMilliseconds(50)->toISOString(),
                'message_persisted_at' => now()->subMilliseconds(20)->toISOString(),
            ],
        );
        $change->update([
            'job_started_at' => now()->subMilliseconds(10),
            'broadcast_dispatched_at' => now()->subMilliseconds(8),
            'client_received_at' => now()->subMilliseconds(4),
            'ui_rendered_at' => now(),
        ]);

        $report = app(RealtimeLatencyReport::class)->generate();
        $this->assertSame(1, $report['sample_size']);
        $this->assertSame(1, $report['webhook_to_rendered']['samples']);
        $this->assertNotNull($report['webhook_to_rendered']['p95_ms']);

        (new RecordWorkerHeartbeat('realtime_worker'))->handle();
        $this->assertDatabaseHas('platform_settings', ['key' => 'realtime_worker_heartbeat']);
    }

    public function test_empty_sync_does_not_query_conversations_or_recalculate_unread(): void
    {
        [, $user] = $this->fixture();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($user)->getJson(route('conversations.sync', ['cursor' => 0]))
            ->assertExactJson(['cursor' => 0, 'changes' => []]);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertEmpty(array_filter($queries, fn ($q) => str_contains($q['query'], 'from "conversations"')));
    }

    public function test_expired_cursor_requires_snapshot_without_exposing_other_tenant(): void
    {
        [$organization, $user, , $conversation] = $this->fixture();
        DB::table('conversation_change_watermarks')->insert([
            'organization_id' => $organization->id, 'purged_through' => 100,
        ]);
        $this->actingAs($user)->getJson(route('conversations.sync', ['cursor' => 3]))
            ->assertExactJson(['requires_full_sync' => true, 'cursor' => 100]);
        $this->getJson(route('conversations.sync', ['full_sync' => 1]))
            ->assertJsonPath('full_sync', true)->assertJsonPath('cursor', 100)
            ->assertJsonPath('conversations.0.id', $conversation->id);
        $this->getJson(route('conversations.sync', ['full_sync' => 1, 'filter' => 'closed']))
            ->assertJsonCount(0, 'conversations');
    }

    public function test_purge_is_explicit_and_preserves_new_changes(): void
    {
        [$organization, , , $conversation] = $this->fixture();
        $old = app(ConversationChangeRecorder::class)->recordConversation($conversation);
        $old->update(['created_at' => now()->subDays(10)]);
        $new = app(ConversationChangeRecorder::class)->recordConversation($conversation);
        $this->artisan('sync:retention', ['organization' => $organization->id, '--purge' => true])->assertFailed();
        $this->assertDatabaseHas('conversation_changes', ['id' => $old->id]);
        $this->artisan('sync:retention', ['organization' => $organization->id, '--before' => now()->subDay()->toDateString(), '--purge' => true])->assertSuccessful();
        $this->assertDatabaseMissing('conversation_changes', ['id' => $old->id]);
        $this->assertDatabaseHas('conversation_changes', ['id' => $new->id]);
        $this->assertDatabaseHas('conversation_change_watermarks', ['organization_id' => $organization->id, 'purged_through' => $old->id]);
    }

    public function test_snapshot_respects_tenant_and_page_limit(): void
    {
        [$organization, $user, , $conversation] = $this->fixture();
        for ($i = 0; $i < 25; $i++) {
            $copy = $conversation->replicate();
            $copy->saveQuietly();
        }
        [, , , $otherConversation] = $this->fixture();
        $data = $this->actingAs($user)->getJson(route('conversations.sync', ['full_sync' => 1]))
            ->assertOk()->assertJsonCount(20, 'conversations')->json();
        $this->assertNotContains($otherConversation->id, array_column($data['conversations'], 'id'));
        $this->getJson(route('conversations.sync', ['full_sync' => 1, 'page' => 2]))->assertJsonCount(6, 'conversations');
    }

    public function test_empty_sync_local_baseline(): void
    {
        [, $user] = $this->fixture();
        $this->actingAs($user);
        $samples = [];
        for ($i = 0; $i < 50; $i++) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $started = hrtime(true);
            $response = $this->getJson(route('conversations.sync', ['cursor' => 0]));
            $duration = (hrtime(true) - $started) / 1e6;
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $response->assertExactJson(['cursor' => 0, 'changes' => []]);
            $samples[] = ['duration_ms' => $duration, 'db_ms' => array_sum(array_column($queries, 'time')),
                'queries' => count($queries), 'bytes' => strlen($response->getContent())];
        }
        $report = ['environment' => 'PHPUnit in-process SQLite memory, sequential, NOT production load', 'samples' => 50];
        foreach (['duration_ms', 'db_ms', 'queries', 'bytes'] as $key) {
            $values = array_column($samples, $key);
            sort($values);
            foreach ([50, 95, 99] as $p) {
                $report[$key]['p'.$p] = round($values[(int) ceil(count($values) * $p / 100) - 1], 3);
            }
        }
        fwrite(STDOUT, '\nSYNC_BASELINE '.json_encode($report).'\n');
    }

    private function fixture(): array
    {
        $organization = Organization::query()->create([
            'name' => 'Realtime tenant', 'timezone' => 'America/Sao_Paulo', 'plan' => 'pro', 'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id, 'role' => User::ROLE_ADMIN, 'is_active' => true,
        ]);
        $department = Department::query()->create([
            'organization_id' => $organization->id, 'name' => 'Support', 'slug' => 'support', 'is_active' => true,
        ]);
        $department->users()->attach($user->id, [
            'organization_id' => $organization->id,
            'role' => 'member',
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id, 'name' => 'Contact', 'phone' => '5511999999999', 'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'requester_user_id' => $user->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'canonical_status' => 'waiting_agent',
            'priority' => 'normal',
            'origin' => 'internal_portal',
        ]);

        return [$organization, $user, $department, $conversation];
    }
}
