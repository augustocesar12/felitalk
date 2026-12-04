<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\PlatformSetting;
use App\Models\WhatsappInstance;
use App\Services\Messaging\GovernorDecisionRecorder;
use App\Services\Messaging\GovernorScopeResolver;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessageGovernor;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\OutboundMessageIntent;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSender;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Tenancy\TenantContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Symfony\Component\Process\Process;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;
use Throwable;

/** Opt-in multiprocess proof; run only against the dedicated disposable MySQL schema. */
class MessageGovernorAtomicMySqlTest extends TestCase
{
    public function test_two_anti_loop_workers_start_one_pause_without_provider_calls(): void
    {
        if (getenv('GOVERNOR_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires explicit disposable MySQL opt-in.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('felitalk_g02b', DB::getDatabaseName());
        $this->prepareProbeTables();
        $run = bin2hex(random_bytes(8));
        $organization = Organization::create(['name' => 'Anti-loop '.$run, 'is_active' => true, 'plan' => 'pro']);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Service',
            'slug' => 'anti-loop-'.$run, 'is_active' => true, 'is_default' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Anti-loop',
            'provider' => 'evolution_go', 'instance_key' => 'anti-loop-'.$run, 'base_url' => 'https://evolution.example.test',
            'api_key' => 'test-only', 'status' => 'connected', 'is_active' => true]);
        GovernorScopeFixture::enableAll($organization, $instance);
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)->update([
            'value' => json_encode(['mode' => 'enforce', 'policies' => ['anti_loop' => 'enforce']], JSON_THROW_ON_ERROR),
        ]);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic',
            'phone' => '5511999900000', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'origin' => 'whatsapp', 'status' => 'waiting']);
        for ($i = 0; $i < 7; $i++) {
            $inbound = $i % 2 === 0;
            $at = now()->subSeconds(14 - $i);
            $conversation->messages()->create([
                'organization_id' => $organization->id,
                'whatsapp_instance_id' => $instance->id,
                'department_id' => $department->id,
                'external_message_id' => 'anti-loop-'.$run.'-'.$i,
                'direction' => $inbound ? 'inbound' : 'outbound',
                'sender_type' => $inbound ? 'contact' : 'system',
                'outbound_source' => $inbound ? null : 'automation',
                'outbound_purpose' => $inbound ? null : 'conversation',
                'message_type' => 'text',
                'body' => 'Synthetic '.$i,
                'status' => $inbound ? 'received' : 'sent',
                'received_at' => $inbound ? $at : null,
                'sent_at' => $inbound ? null : $at,
            ]);
        }
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText($conversation, 'Candidate one', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $second = $intents->createSystemText($conversation, 'Candidate two', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $worker = base_path('tests/Support/mysql_atomic_worker.php');
        $one = new Process([PHP_BINARY, $worker, (string) $first->id, $run, 'one'], null, ['MESSAGE_ANTI_LOOP_MODE' => 'enforce']);
        $two = new Process([PHP_BINARY, $worker, (string) $second->id, $run, 'two'], null, ['MESSAGE_ANTI_LOOP_MODE' => 'enforce']);
        try {
            foreach ([$one, $two] as $process) {
                $process->setTimeout(30);
                $process->start();
            }
            foreach ([$one, $two] as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());
            }
            $this->assertSame(0, DB::table('g02b_provider_probe')->where('run_id', $run)->count());
            $this->assertSame(1, $conversation->events()->where('event_type', 'conversation.anti_loop_paused')->count());
            $this->assertSame(['anti_loop_detected', 'anti_loop_paused'], ConversationMessage::query()
                ->whereIn('id', [$first->id, $second->id])->pluck('governor_reason_code')->sort()->values()->all());
            $this->assertSame(['suppressed', 'suppressed'], [$first->fresh()->status, $second->fresh()->status]);
        } finally {
            $one->stop();
            $two->stop();
            PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
                ->update(['value' => json_encode(['mode' => 'enforce'], JSON_THROW_ON_ERROR)]);
        }
    }

    public function test_two_workers_generating_contextually_equivalent_menus_send_once(): void
    {
        if (getenv('GOVERNOR_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires explicit disposable MySQL opt-in.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('felitalk_g02b', DB::getDatabaseName());
        $this->prepareProbeTables();
        $run = bin2hex(random_bytes(8));
        $organization = Organization::create(['name' => 'Context '.$run, 'is_active' => true, 'plan' => 'pro']);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Service',
            'slug' => 'context-'.$run, 'is_active' => true, 'is_public_entry' => true, 'is_default' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Context',
            'provider' => 'evolution_go', 'instance_key' => 'context-'.$run, 'base_url' => 'https://evolution.example.test',
            'api_key' => 'test-only', 'status' => 'connected', 'is_active' => true]);
        GovernorScopeFixture::enableAll($organization, $instance);
        $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Probe',
            'phone' => '5511999900000', 'is_active' => true]);
        $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id, 'origin' => 'whatsapp',
            'status' => 'waiting', 'metadata' => ['awaiting_department_selection' => true]]);
        $seed = $conversation->messages()->create(['organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id, 'direction' => 'inbound', 'sender_type' => 'contact',
            'message_type' => 'text', 'body' => 'Ola', 'status' => 'received']);
        $worker = base_path('tests/Support/mysql_atomic_worker.php');
        $one = new Process([PHP_BINARY, $worker, (string) $seed->id, $run, 'one'], null, ['G02E_GENERATE_MENU' => '1']);
        $two = new Process([PHP_BINARY, $worker, (string) $seed->id, $run, 'two'], null, ['G02E_GENERATE_MENU' => '1']);
        $one->setTimeout(30);
        $two->setTimeout(30);
        $one->start();
        $two->start();
        $one->wait();
        $two->wait();
        $this->assertTrue($one->isSuccessful(), $one->getErrorOutput().' '.$one->getOutput());
        $this->assertTrue($two->isSuccessful(), $two->getErrorOutput().' '.$two->getOutput());
        $this->assertSame(1, DB::table('g02b_provider_probe')->where('run_id', $run)->count());
        $this->assertSame(['sent', 'suppressed'], $conversation->messages()->where('direction', 'outbound')
            ->pluck('status')->sort()->values()->all());
        $this->assertSame('received', $seed->fresh()->status);
        fwrite(STDERR, 'G02E_MYSQL_CONTEXTUAL_MENUS '.json_encode([
            'first' => json_decode($one->getOutput(), true), 'second' => json_decode($two->getOutput(), true),
            'provider_calls' => 1,
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }

    public function test_two_feedback_producers_for_same_inbound_send_once_in_off_shadow_and_enforce(): void
    {
        if (getenv('GOVERNOR_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires explicit disposable MySQL opt-in.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('felitalk_g02b', DB::getDatabaseName());
        $this->prepareProbeTables();
        foreach (['off', 'shadow', 'enforce'] as $mode) {
            config(['event_engine.enabled' => false, 'message_governor.enabled' => $mode === 'enforce',
                'message_governor.shadow_enabled' => $mode === 'shadow']);
            $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([new MySqlRecordingProvider]));
            $run = bin2hex(random_bytes(8));
            $organization = Organization::create(['name' => 'Feedback '.$run, 'is_active' => true, 'plan' => 'pro']);
            $department = Department::create(['organization_id' => $organization->id, 'name' => 'Service',
                'slug' => 'feedback-'.$run, 'is_active' => true, 'is_public_entry' => true]);
            $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Feedback',
                'provider' => 'evolution_go', 'instance_key' => 'feedback-'.$run, 'base_url' => 'https://evolution.example.test',
                'api_key' => 'test-only', 'status' => 'connected', 'is_active' => true]);
            GovernorScopeFixture::enableAll($organization, $instance);
            $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic', 'phone' => '5511999900000']);
            $conversation = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
                'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id, 'origin' => 'whatsapp',
                'status' => 'waiting', 'metadata' => DepartmentSelectionService::awaitingMetadata()]);
            $seed = $conversation->messages()->create(['organization_id' => $organization->id,
                'whatsapp_instance_id' => $instance->id, 'direction' => 'inbound', 'sender_type' => 'contact',
                'message_type' => 'text', 'body' => 'Ola', 'status' => 'received']);
            app(TenantContext::class)->run($organization->id, fn () => app(DepartmentSelectionService::class)
                ->handleIncomingMessage($conversation, $seed));
            $invalid = $conversation->messages()->create(['organization_id' => $organization->id,
                'whatsapp_instance_id' => $instance->id, 'direction' => 'inbound', 'sender_type' => 'contact',
                'message_type' => 'text', 'body' => '???', 'status' => 'received']);
            $workers = [];
            foreach (['one', 'two'] as $name) {
                $worker = new Process([PHP_BINARY, base_path('tests/Support/mysql_atomic_worker.php'), (string) $invalid->id, $run, $name], null,
                    ['G04_INVALID_FEEDBACK' => '1', 'G04_SCOPE_MODE' => $mode, 'G02B_SKIP_BARRIER' => '1']);
                $worker->setTimeout(30);
                $worker->start();
                $workers[] = $worker;
            }
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().' '.$worker->getOutput());
            }
            $this->assertSame(1, DB::table('g02b_provider_probe')->where('run_id', $run)->count(), $mode);
            $this->assertSame(1, $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->count(), $mode);
            $this->assertSame('sent', $conversation->messages()->where('payload->event_type', 'department_selection.invalid')->value('status'), $mode);
            fwrite(STDERR, 'INVALID_FEEDBACK_CONCURRENCY '.json_encode(['mode' => $mode, 'provider_calls' => 1, 'intent_count' => 1]).PHP_EOL);
        }
    }

    public function test_two_distinct_equivalent_intents_have_only_one_provider_call(): void
    {
        if (getenv('GOVERNOR_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires explicit disposable MySQL opt-in.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('felitalk_g02b', DB::getDatabaseName());
        $this->prepareProbeTables();

        $runId = bin2hex(random_bytes(8));
        $organization = Organization::create([
            'name' => 'G02B '.$runId, 'is_active' => true, 'plan' => 'pro',
            'settings' => ['automation_engine' => 'external'],
        ]);
        $department = Department::create([
            'organization_id' => $organization->id, 'name' => 'Service',
            'slug' => 'g02b-'.$runId, 'is_default' => true, 'is_active' => true,
        ]);
        $instance = WhatsappInstance::create([
            'organization_id' => $organization->id, 'name' => 'G02B',
            'provider' => 'evolution_go', 'instance_key' => 'g02b-'.$runId,
            'base_url' => 'https://evolution.example.test', 'api_key' => 'test-only',
            'status' => 'connected', 'is_active' => true,
        ]);
        $contact = Contact::create([
            'organization_id' => $organization->id, 'name' => 'Test contact',
            'phone' => '5511999'.str_pad((string) $organization->id, 8, '0', STR_PAD_LEFT),
            'is_active' => true,
        ]);
        $conversation = Conversation::create([
            'organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'origin' => 'whatsapp', 'status' => 'waiting', 'opened_at' => now(),
        ]);
        GovernorScopeFixture::enableAll($organization, $instance);
        $intents = app(OutboundIntentService::class);
        $first = $intents->createSystemText($conversation, 'Equivalent '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $second = $intents->createSystemText($conversation, 'Equivalent '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $this->assertNotSame($first->id, $second->id);
        // Both intents survived a known pre-provider evaluation fault. Their
        // simultaneous replay must retain the G0.2-B single-provider guarantee.
        foreach ([$first, $second] as $recovering) {
            $recovering->forceFill([
                'governor_status' => 'evaluation_failed',
                'governor_reason_code' => 'policy_evaluation_failed',
                'payload' => array_merge($recovering->payload ?? [], [
                    'governor_failure' => ['attempts' => 1, 'max_attempts' => 2, 'stage' => 'policy_evaluation_failed'],
                ]),
            ])->save();
        }

        $worker = base_path('tests/Support/mysql_atomic_worker.php');
        $one = new Process([PHP_BINARY, $worker, (string) $first->id, $runId, 'one']);
        $two = new Process([PHP_BINARY, $worker, (string) $second->id, $runId, 'two']);
        $one->setTimeout(30);
        $two->setTimeout(30);
        $one->start();
        $two->start();
        $one->wait();
        $two->wait();
        $this->assertTrue($one->isSuccessful(), $one->getErrorOutput().' '.$one->getOutput());
        $this->assertTrue($two->isSuccessful(), $two->getErrorOutput().' '.$two->getOutput());

        $this->assertSame(1, DB::table('g02b_provider_probe')->where('run_id', $runId)->count());
        $statuses = ConversationMessage::query()->whereIn('id', [$first->id, $second->id])->pluck('status')->sort()->values()->all();
        $this->assertSame(['sent', 'suppressed'], $statuses);
        fwrite(STDERR, 'G02B_MYSQL_SAME_CONVERSATION '.json_encode([
            'first' => json_decode($one->getOutput(), true),
            'second' => json_decode($two->getOutput(), true),
            'provider_calls' => 1,
        ], JSON_THROW_ON_ERROR).PHP_EOL);

        $otherConversation = Conversation::create([
            'organization_id' => $organization->id, 'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
            'origin' => 'whatsapp', 'status' => 'waiting', 'opened_at' => now(),
        ]);
        $otherRun = bin2hex(random_bytes(8));
        $third = $intents->createSystemText($conversation, 'Independent '.$otherRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $fourth = $intents->createSystemText($otherConversation, 'Independent '.$otherRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $three = new Process([PHP_BINARY, $worker, (string) $third->id, $otherRun, 'three']);
        $four = new Process([PHP_BINARY, $worker, (string) $fourth->id, $otherRun, 'four']);
        $three->setTimeout(30);
        $four->setTimeout(30);
        $three->start();
        $four->start();
        $three->wait();
        $four->wait();
        $this->assertTrue($three->isSuccessful(), $three->getErrorOutput().' '.$three->getOutput());
        $this->assertTrue($four->isSuccessful(), $four->getErrorOutput().' '.$four->getOutput());
        $this->assertSame(2, DB::table('g02b_provider_probe')->where('run_id', $otherRun)->count());
        fwrite(STDERR, 'G02B_MYSQL_DISTINCT_CONVERSATIONS '.json_encode([
            'first' => json_decode($three->getOutput(), true),
            'second' => json_decode($four->getOutput(), true),
            'provider_calls' => 2,
        ], JSON_THROW_ON_ERROR).PHP_EOL);

        $transitionRun = bin2hex(random_bytes(8));
        $fifth = $intents->createSystemText($conversation, 'Mode transition '.$transitionRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $sixth = $intents->createSystemText($conversation, 'Mode transition '.$transitionRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $five = new Process([PHP_BINARY, $worker, (string) $fifth->id, $transitionRun, 'five'], null, ['G02B_MANUAL_RELEASE' => '1']);
        $six = new Process([PHP_BINARY, $worker, (string) $sixth->id, $transitionRun, 'six'], null, ['G02B_MANUAL_RELEASE' => '1']);
        $five->setTimeout(30);
        $six->setTimeout(30);
        $five->start();
        $six->start();
        $deadline = microtime(true) + 15;
        while (DB::table('g02b_worker_barrier')->where('run_id', $transitionRun)->count() < 2) {
            $this->assertLessThan($deadline, microtime(true), 'Mode transition barrier timed out.');
            usleep(20_000);
        }
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
            ->update(['value' => json_encode(['mode' => 'off'], JSON_THROW_ON_ERROR)]);
        DB::table('g02b_worker_release')->insert(['run_id' => $transitionRun]);
        $five->wait();
        $six->wait();
        $this->assertTrue($five->isSuccessful(), $five->getErrorOutput().' '.$five->getOutput());
        $this->assertTrue($six->isSuccessful(), $six->getErrorOutput().' '.$six->getOutput());
        $this->assertSame(2, DB::table('g02b_provider_probe')->where('run_id', $transitionRun)->count());
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
            ->update(['value' => json_encode(['mode' => 'enforce'], JSON_THROW_ON_ERROR)]);

        // A second independent connection holds the conversation row. Lock
        // timeout must leave the new intent pending and never call a provider.
        $provider = new MySqlRecordingProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$provider]));
        config(['message_governor.enabled' => true, 'message_governor.shadow_enabled' => false, 'event_engine.enabled' => false]);
        $crashRun = bin2hex(random_bytes(8));
        $crashed = $intents->createSystemText($conversation, 'Crash '.$crashRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $crash = new Process([PHP_BINARY, $worker, (string) $crashed->id, $crashRun, 'crash'], null, [
            'G02B_SKIP_BARRIER' => '1', 'G02B_CRASH_IN_PROVIDER' => '1',
        ]);
        $crash->setTimeout(30);
        $crash->run();
        $this->assertTrue($crash->isSuccessful(), $crash->getErrorOutput());
        $this->assertSame('sending', $crashed->fresh()->status);
        $this->assertSame(1, $crashed->fresh()->send_attempts);
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($crashed));
        $equivalentAfterCrash = $intents->createSystemText($conversation, 'Crash '.$crashRun, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($equivalentAfterCrash));
        $this->assertSame('suppressed', $equivalentAfterCrash->fresh()->status);
        $this->assertCount(0, $provider->sent);

        $later = $intents->createSystemText($conversation, 'Lock timeout '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        config(['database.connections.g02b_locker' => config('database.connections.mysql')]);
        $locker = DB::connection('g02b_locker');
        $locker->beginTransaction();
        try {
            $locker->table('conversations')->where('id', $conversation->id)->lockForUpdate()->first();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($later));
                $this->fail('The conversation lock should time out.');
            } catch (Throwable $exception) {
                $this->assertStringContainsString('Lock wait timeout', $exception->getMessage());
            }
            $this->assertSame('pending', $later->fresh()->status);
            $this->assertCount(0, $provider->sent);
        } finally {
            $locker->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($later));
        $this->assertSame('sent', $later->fresh()->status);
        $this->assertCount(1, $provider->sent);

        $nested = $intents->createSystemText($conversation, 'Outer transaction '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        DB::beginTransaction();
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($nested));
            $this->fail('Provider dispatch must not occur inside a caller-owned transaction.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('caller-owned transaction', $exception->getMessage());
        } finally {
            DB::rollBack();
        }
        $this->assertSame('pending', $nested->fresh()->status);
        $this->assertCount(1, $provider->sent);
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($nested));
        $this->assertSame('sent', $nested->fresh()->status);

        $persistFailure = $intents->createSystemText($conversation, 'Persistence failure '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        DB::unprepared('DROP TRIGGER IF EXISTS g02b_fail_result_persist');
        DB::unprepared('CREATE TRIGGER g02b_fail_result_persist BEFORE UPDATE ON conversation_messages FOR EACH ROW '
            .'BEGIN IF NEW.id = '.(int) $persistFailure->id." AND NEW.status = 'sent' THEN "
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'simulated result persistence failure'; END IF; END");
        $sentBeforeFailure = count($provider->sent);
        try {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($persistFailure));
            $this->fail('The result write should fail after the fake provider call.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('simulated result persistence failure', $exception->getMessage());
        } finally {
            DB::unprepared('DROP TRIGGER IF EXISTS g02b_fail_result_persist');
        }
        $this->assertSame($sentBeforeFailure + 1, count($provider->sent));
        $this->assertSame('sending', $persistFailure->fresh()->status);
        $this->assertTrue((bool) data_get($persistFailure->fresh()->payload, 'delivery_uncertain'));
        $this->assertTrue((bool) data_get($persistFailure->fresh()->payload, 'requires_reconciliation'));
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($persistFailure));
        $this->assertSame($sentBeforeFailure + 1, count($provider->sent));
        $equivalentAfterPersistenceFailure = $intents->createSystemText($conversation, 'Persistence failure '.$runId, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($equivalentAfterPersistenceFailure));
        $this->assertSame('suppressed', $equivalentAfterPersistenceFailure->fresh()->status);

        $modeProvider = new MySqlRecordingProvider;
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([$modeProvider]));
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
            ->update(['value' => json_encode(['mode' => 'shadow'], JSON_THROW_ON_ERROR)]);
        $modeBody = 'Shadow to enforce '.$runId;
        $shadowFirst = $intents->createSystemText($conversation, $modeBody, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $shadowSecond = $intents->createSystemText($conversation, $modeBody, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        foreach ([$shadowFirst, $shadowSecond] as $shadowMessage) {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($shadowMessage));
            $this->assertSame('sent', $shadowMessage->fresh()->status);
        }
        $this->assertSame('shadow_would_suppress', $shadowSecond->fresh()->governor_reason_code);
        PlatformSetting::query()->where('key', GovernorScopeResolver::GLOBAL_SETTING_KEY)
            ->update(['value' => json_encode(['mode' => 'enforce'], JSON_THROW_ON_ERROR)]);
        $enforceFirst = $intents->createSystemText($conversation, $modeBody, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        $enforceSecond = $intents->createSystemText($conversation, $modeBody, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
        foreach ([$enforceFirst, $enforceSecond] as $enforceMessage) {
            app(TenantContext::class)->run($organization, fn () => app(OutboundDispatchService::class)->dispatch($enforceMessage));
        }
        $this->assertSame('sent', $enforceFirst->fresh()->status);
        $this->assertSame('suppressed', $enforceSecond->fresh()->status);
        $this->assertCount(3, $modeProvider->sent);
        $this->benchmarkDecisionCosts($organization, $conversation, $otherConversation, $intents);
    }

    private function prepareProbeTables(): void
    {
        if (! Schema::hasTable('g02b_worker_barrier')) {
            Schema::create('g02b_worker_barrier', function (Blueprint $table): void {
                $table->id();
                $table->string('run_id', 32);
                $table->string('worker', 16);
                $table->unique(['run_id', 'worker']);
            });
        }
        if (! Schema::hasTable('g02b_provider_probe')) {
            Schema::create('g02b_provider_probe', function (Blueprint $table): void {
                $table->id();
                $table->string('run_id', 32);
                $table->unsignedBigInteger('message_id');
                $table->string('worker', 16);
                $table->timestamp('created_at');
            });
        }
        if (! Schema::hasTable('g02b_worker_release')) {
            Schema::create('g02b_worker_release', function (Blueprint $table): void {
                $table->id();
                $table->string('run_id', 32)->unique();
            });
        }
    }

    private function benchmarkDecisionCosts(
        Organization $organization,
        Conversation $conversation,
        Conversation $otherConversation,
        OutboundIntentService $intents,
    ): void {
        $queryCount = 0;
        DB::listen(static function () use (&$queryCount): void {
            $queryCount++;
        });
        $samples = ['configuration' => [], 'baseline_sequential' => [], 'no_collision' => [], 'collision' => [], 'distinct_conversations' => []];
        $measure = function (string $group, callable $callback) use (&$samples, &$queryCount): void {
            $queryCount = 0;
            $startedAt = microtime(true);
            $callback();
            $samples[$group][] = [
                'ms' => round((microtime(true) - $startedAt) * 1000, 3),
                'queries' => $queryCount,
            ];
        };
        for ($i = 0; $i < 20; $i++) {
            $measure('configuration', fn () => app(GovernorScopeResolver::class)->resolveScope(
                $organization->id, $conversation->whatsapp_instance_id,
            ));
        }
        for ($i = 0; $i < 20; $i++) {
            $message = $intents->createSystemText($conversation, 'Baseline '.$i.' '.bin2hex(random_bytes(4)), OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
            $measure('baseline_sequential', fn () => app(TenantContext::class)->run($organization, function () use ($message): void {
                $intent = OutboundMessageIntent::fromMessage($message);
                $decision = app(MessageGovernor::class)->evaluate($intent);
                app(GovernorDecisionRecorder::class)->record($message, $intent, $decision);
                app(OutboundMessageSender::class)->send($message);
            }));
        }
        for ($i = 0; $i < 20; $i++) {
            $message = $intents->createSystemText($conversation, 'Unique '.$i.' '.bin2hex(random_bytes(4)), OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
            $measure('no_collision', fn () => app(TenantContext::class)->run(
                $organization, fn () => app(OutboundDispatchService::class)->dispatch($message),
            ));
        }
        for ($i = 0; $i < 20; $i++) {
            $message = $intents->createSystemText($conversation, 'Collision benchmark', OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
            $measure('collision', fn () => app(TenantContext::class)->run(
                $organization, fn () => app(OutboundDispatchService::class)->dispatch($message),
            ));
        }
        for ($i = 0; $i < 20; $i++) {
            $target = $i % 2 === 0 ? $conversation : $otherConversation;
            $message = $intents->createSystemText($target, 'Parallel scope '.$i, OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation);
            $measure('distinct_conversations', fn () => app(TenantContext::class)->run(
                $organization, fn () => app(OutboundDispatchService::class)->dispatch($message),
            ));
        }
        $summary = [];
        foreach ($samples as $group => $values) {
            $milliseconds = array_column($values, 'ms');
            $queries = array_column($values, 'queries');
            sort($milliseconds);
            sort($queries);
            $summary[$group] = [
                'samples' => count($values),
                'latency_ms_p50' => $milliseconds[9],
                'latency_ms_p95' => $milliseconds[18],
                'queries_p50' => $queries[9],
                'queries_p95' => $queries[18],
            ];
        }
        fwrite(STDERR, 'G02B_MYSQL_BENCHMARK '.json_encode($summary, JSON_THROW_ON_ERROR).PHP_EOL);
    }
}

final class MySqlRecordingProvider implements MessagingProvider
{
    public array $sent = [];

    public function key(): string
    {
        return 'evolution_go';
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        throw new \RuntimeException('Not used.');
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        $this->sent[] = $message;

        return new ProviderMessageResult(ok: true, status: 200, providerMessageId: 'mysql-test-'.bin2hex(random_bytes(8)));
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
