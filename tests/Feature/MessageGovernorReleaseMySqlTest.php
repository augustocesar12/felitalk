<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Messaging\CanonicalMessageType;
use App\Services\Messaging\ConversationAutomationState;
use App\Services\Messaging\DuplicateSuppressionPolicy;
use App\Services\Messaging\GovernorEvaluationContext;
use App\Services\Messaging\GovernorReasonCode;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePriority;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Refuses non-empty schemas; opt-in proof using synthetic data only. */
class MessageGovernorReleaseMySqlTest extends TestCase
{
    public function test_additive_migrations_preserve_legacy_rows_and_old_writer_contract(): void
    {
        if (getenv('GOVERNOR_MYSQL_RELEASE') !== '1') {
            $this->markTestSkipped('Requires a new disposable release schema.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertMatchesRegularExpression('/^felitalk_g03_schema_[a-z0-9_]+$/D', DB::getDatabaseName());
        $this->assertFalse(Schema::hasTable('migrations'), 'Refusing an existing schema.');
        $governorPaths = glob(database_path('migrations/2026_10_07_00000*.php'));
        $basePaths = array_values(array_diff(glob(database_path('migrations/*.php')), $governorPaths));
        $this->assertCount(2, $governorPaths);
        $this->assertSame(0, Artisan::call('migrate', ['--path' => $basePaths, '--realpath' => true, '--force' => true]));
        $this->assertFalse(Schema::hasColumn('conversation_messages', 'governor_status'));

        $organization = Organization::create(['name' => 'Synthetic release probe', 'is_active' => true, 'plan' => 'pro']);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Probe', 'slug' => 'probe',
            'is_active' => true, 'is_default' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Probe',
            'provider' => 'evolution_go', 'instance_key' => 'release-probe', 'status' => 'connected', 'is_active' => true,
            'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only']);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic contact',
            'phone' => '5511999900000', 'is_active' => true]);
        $conversations = [];
        for ($index = 0; $index < 50; $index++) {
            $conversations[] = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
                'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
                'status' => 'waiting', 'origin' => 'whatsapp'])->id;
        }
        $legacy = ['organization_id' => $organization->id, 'conversation_id' => $conversations[0],
            'whatsapp_instance_id' => $instance->id, 'direction' => 'outbound', 'sender_type' => 'system',
            'message_type' => 'text', 'body' => str_repeat('synthetic ', 20), 'status' => 'sent',
            'created_at' => now(), 'updated_at' => now()];
        $started = microtime(true);
        for ($batch = 0; $batch < 100; $batch++) {
            $rows = [];
            for ($index = 0; $index < 1000; $index++) {
                $rows[] = array_merge($legacy, ['conversation_id' => $conversations[$index % 50],
                    'status' => $index % 10 === 0 ? 'failed' : 'sent', 'direction' => $index % 3 === 0 ? 'inbound' : 'outbound']);
            }
            DB::table('conversation_messages')->insert($rows);
        }
        $seedMs = round((microtime(true) - $started) * 1000, 2);
        $before = DB::selectOne('SELECT COUNT(*) AS total, SUM(LENGTH(body)) AS bytes FROM conversation_messages');
        $timings = [];
        foreach ($governorPaths as $path) {
            $started = microtime(true);
            $this->assertSame(0, Artisan::call('migrate', ['--path' => [$path], '--realpath' => true, '--force' => true]));
            $timings[basename($path)] = round((microtime(true) - $started) * 1000, 2);
        }
        $after = DB::selectOne('SELECT COUNT(*) AS total, SUM(LENGTH(body)) AS bytes FROM conversation_messages');
        $this->assertEquals($before, $after);
        $this->assertSame(100000, (int) $after->total);
        $this->assertSame(100000, DB::table('conversation_messages')->whereNull('outbound_source')->whereNull('idempotency_key')->count());
        $this->assertSame(0, (int) DB::table('conversation_messages')->sum('send_attempts'));
        // Old application writes omit every new column and must still work.
        DB::table('conversation_messages')->insert([$legacy, $legacy]);
        $this->assertSame(100002, DB::table('conversation_messages')->count());
        DB::table('conversation_messages')->insert(array_merge($legacy, ['idempotency_key' => 'probe-key']));
        try {
            DB::table('conversation_messages')->insert(array_merge($legacy, ['idempotency_key' => 'probe-key']));
            $this->fail('Scoped duplicate key must be rejected.');
        } catch (QueryException $exception) {
            $this->assertSame(1062, $exception->errorInfo[1]);
        }
        $other = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Other',
            'provider' => 'evolution_go', 'instance_key' => 'other-probe', 'status' => 'connected', 'is_active' => true,
            'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only']);
        DB::table('conversation_messages')->insert(array_merge($legacy,
            ['whatsapp_instance_id' => $other->id, 'idempotency_key' => 'probe-key']));
        $this->assertSame(2, DB::table('conversation_messages')->where('idempotency_key', 'probe-key')->count());
        $indexes = collect(DB::select('SHOW INDEX FROM conversation_messages'))->groupBy('Key_name');
        foreach (['conv_msg_governor_status_idx', 'conv_msg_dedup_lookup_idx', 'conv_msg_outbound_idempotency_unique'] as $name) {
            $this->assertTrue($indexes->has($name));
        }
        $this->assertSame(['organization_id', 'whatsapp_instance_id', 'idempotency_key'],
            $indexes['conv_msg_outbound_idempotency_unique']->pluck('Column_name')->all());
        $this->assertSame(0, (int) $indexes['conv_msg_outbound_idempotency_unique']->first()->Non_unique);
        $messageId = DB::table('conversation_messages')->insertGetId(array_merge($legacy, ['conversation_id' => $conversations[1]]));
        $intent = new OutboundMessageIntent($organization->id, $conversations[1], $instance->id, $messageId,
            '5511999900000', CanonicalMessageType::Text, OutboundMessageSource::Automation,
            OutboundMessagePurpose::Conversation, OutboundMessagePriority::Normal, content: $legacy['body']);
        $context = new GovernorEvaluationContext(Conversation::findOrFail($conversations[1]), ConversationAutomationState::AutomationActive);
        $policy = app(DuplicateSuppressionPolicy::class);
        $this->assertNull($policy->evaluate($intent, $context));
        DB::table('conversation_messages')->where('id', '<=', 1000)->update(['deduplication_fingerprint' => $context->metadata['fingerprint']]);
        DB::enableQueryLog();
        $this->assertSame(GovernorReasonCode::DuplicateWithinWindow, $policy->evaluate($intent, $context)?->reason);
        $query = collect(DB::getQueryLog())->last();
        DB::disableQueryLog();
        DB::flushQueryLog();
        $explain = DB::select('EXPLAIN '.$query['query'], $query['bindings']);
        if (str_contains((string) $explain[0]->type, '|filter')) {
            // MariaDB may use a selective rowid filter as a second index.
            // Verify the index actually used by that filter, not possible_keys.
            $jsonPlan = DB::select('EXPLAIN FORMAT=JSON '.$query['query'], $query['bindings']);
            $filters = [];
            $visit = function (array $node) use (&$visit, &$filters): void {
                if (isset($node['rowid_filter']['range']['key'])) {
                    $filters[] = $node['rowid_filter']['range']['key'];
                }
                foreach ($node as $value) {
                    if (is_array($value)) {
                        $visit($value);
                    }
                }
            };
            $visit(json_decode($jsonPlan[0]->EXPLAIN, true, flags: JSON_THROW_ON_ERROR));
            $this->assertContains('conv_msg_dedup_lookup_idx', $filters);
            $this->assertContains(explode('|', $explain[0]->type)[0], ['ref', 'range', 'eq_ref']);
        } else {
            $this->assertSame('conv_msg_dedup_lookup_idx', $explain[0]->key);
        }
        $latencies = [];
        for ($sample = 0; $sample < 20; $sample++) {
            $started = microtime(true);
            $this->assertCount(1, DB::select($query['query'], $query['bindings']));
            $latencies[] = round((microtime(true) - $started) * 1000, 3);
        }
        sort($latencies);
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        fwrite(STDERR, 'G03_MYSQL_RELEASE '.json_encode(['rows' => 100000, 'conversations' => 50,
            'synthetic_body_bytes' => 200, 'seed_ms' => $seedMs, 'migration_ms' => $timings,
            'explain_key' => $explain[0]->key, 'explain_type' => $explain[0]->type, 'legacy_rows_preserved' => true,
            'duplicate_query_ms_p50' => $latencies[9], 'duplicate_query_ms_p95' => $latencies[18],
            'warning' => 'Local synthetic data; not production lock duration or volume.'], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
