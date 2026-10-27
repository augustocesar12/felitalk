<?php

namespace Tests\Feature;

use App\Jobs\ProcessDomainEvent;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\MessagingProviderRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\ConversationRaceProvider;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

/** Committed fixtures: real HTTP kernels in independent PHP processes. */
class ConversationCreationAtomicMySqlTest extends TestCase
{
    public function test_real_webhooks_serialize_resolution_under_both_mysql_isolation_levels(): void
    {
        if (getenv('G04A3_MYSQL') !== '1') {
            $this->markTestSkipped('Requires a new disposable loopback MySQL schema.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('127.0.0.1', config('database.connections.mysql.host'));
        $this->assertSame('felitalk_g04a3', DB::getDatabaseName());
        $this->assertFalse(Schema::hasTable('migrations'), 'Refusing an existing schema.');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        Schema::create('conversation_race_barrier', function (Blueprint $table): void {
            $table->string('run_id', 32);
            $table->string('worker', 8);
            $table->unique(['run_id', 'worker']);
        });
        Schema::create('conversation_race_provider', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('message_id');
        });
        Http::preventStrayRequests();
        Queue::fake();
        $this->app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([
            new ConversationRaceProvider('evolution_go'), new ConversationRaceProvider('whatsapp_cloud_api'),
        ]));
        foreach (['REPEATABLE READ', 'READ COMMITTED'] as $isolation) {
            foreach (['off', 'shadow', 'enforce'] as $mode) {
                foreach (['evolution_go', 'whatsapp_cloud_api'] as $provider) {
                    foreach (['existing', 'new'] as $variant) {
                        $this->scenario($isolation, $mode, $provider, $variant);
                    }
                }
            }
            foreach (['duplicate', 'four', 'same_channel', 'different_channel', 'different_contact', 'different_tenant', 'menu_off', 'external', 'internal', 'open', 'reopen', 'old_closed', 'rollback', 'assignment', 'timeout', 'deadlock'] as $variant) {
                $this->scenario($isolation, 'off', 'evolution_go', $variant);
            }
            foreach (['off', 'shadow', 'enforce'] as $mode) {
                $this->scenario($isolation, $mode, 'evolution_go', 'observed_identity');
            }
        }
    }

    private function scenario(string $isolation, string $mode, string $provider, string $variant): void
    {
        $run = bin2hex(random_bytes(8));
        $organization = Organization::create(['name' => 'Synthetic '.$run, 'is_active' => true, 'plan' => 'pro',
            'settings' => $variant === 'external' ? ['automation_engine' => 'external'] : []]);
        $department = Department::create(['organization_id' => $organization->id, 'name' => 'Public', 'slug' => $run,
            'is_default' => true, 'is_active' => true, 'is_public_entry' => true]);
        $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Synthetic',
            'instance_key' => 'race-'.$run, 'provider' => $provider, 'phone_number' => '5511000000001',
            'is_active' => true, 'status' => 'connected', 'base_url' => 'https://fake.example.test', 'api_key' => 'test-only',
            'settings' => ['cloud_api_access_token' => 'test-only', 'cloud_api_phone_number_id' => $run,
                'cloud_api_app_secret' => 'race-secret', 'reopen_department_menu_enabled' => $variant !== 'menu_off',
                'internal_service_enabled' => $variant === 'internal', 'auto_reply_enabled' => false]]);
        GovernorScopeFixture::enableAll($organization, $instance);
        if ($variant === 'observed_identity') {
            $instance->update(['settings' => array_merge($instance->settings, [
                'evolution_connected_phone_number' => '5511000000009',
                'evolution_phone_identity_mismatch' => true,
            ])]);
            $this->assertSame('5511000000009', $instance->displayPhoneNumber());
        }
        config(['event_engine.enabled' => true, 'message_governor.enabled' => $mode === 'enforce',
            'message_governor.shadow_enabled' => $mode === 'shadow']);
        $phone = '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT);
        if ($variant === 'deadlock') {
            Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic', 'phone' => $phone.'1',
                'metadata' => ['provider_jid' => $phone.'1@s.whatsapp.net']]);
        }
        $contact = null;
        if ($variant !== 'new') {
            $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic', 'phone' => $phone,
                'is_active' => true, 'metadata' => ['provider_jid' => $phone.'@s.whatsapp.net']]);
        }
        $previous = null;
        $newDepartment = null;
        $newOwner = null;
        if ($variant === 'assignment') {
            $newOwner = User::factory()->create(['organization_id' => $organization->id]);
            $newDepartment = Department::create(['organization_id' => $organization->id, 'name' => 'Assigned', 'slug' => $run.'-assigned',
                'is_default' => false, 'is_active' => true, 'is_public_entry' => false]);
        }
        if (in_array($variant, ['open', 'reopen', 'old_closed', 'assignment', 'internal'], true)) {
            $previous = Conversation::create(['organization_id' => $organization->id, 'contact_id' => $contact->id,
                'whatsapp_instance_id' => $instance->id, 'current_department_id' => $department->id,
                'status' => in_array($variant, ['open', 'assignment', 'internal'], true) ? 'open' : 'closed', 'origin' => 'whatsapp',
                'closed_at' => $variant === 'old_closed' ? now()->subHours(25) : now(),
                'metadata' => $variant === 'internal' ? ['awaiting_internal_registration' => true] : []]);
        }
        $secondInstance = $instance;
        $tenantIds = [$organization->id];
        if ($variant === 'different_tenant') {
            $otherOrganization = Organization::create(['name' => 'Other '.$run, 'plan' => 'pro', 'is_active' => true]);
            Department::create(['organization_id' => $otherOrganization->id, 'name' => 'Other', 'slug' => $run.'-other',
                'is_default' => true, 'is_active' => true, 'is_public_entry' => true]);
            $secondInstance = $instance->replicate();
            $secondInstance->organization_id = $otherOrganization->id;
            $secondInstance->instance_key .= '-other';
            $secondInstance->save();
            Contact::create(['organization_id' => $otherOrganization->id, 'name' => 'Synthetic', 'phone' => $phone,
                'metadata' => ['provider_jid' => $phone.'@s.whatsapp.net']]);
            $tenantIds[] = $otherOrganization->id;
        }
        if (in_array($variant, ['same_channel', 'different_channel'], true)) {
            $secondInstance = $instance->replicate();
            $secondInstance->instance_key .= '-second';
            $secondInstance->phone_number = $variant === 'same_channel' ? $instance->phone_number : '5511000000002';
            $secondInstance->save();
        }
        $count = $variant === 'four' ? 4 : ($variant === 'timeout' ? 1 : 2);
        $holder = null;
        if ($variant === 'timeout') {
            config(['database.connections.race_holder' => config('database.connections.mysql')]);
            $holder = DB::connection('race_holder');
            $holder->beginTransaction();
            $holder->table('contacts')->where('id', $contact->id)->lockForUpdate()->first();
        }
        $processes = [];
        for ($worker = 0; $worker < $count; $worker++) {
            $workerPhone = in_array($variant, ['different_contact', 'deadlock'], true) && $worker === 1 ? $phone.'1' : $phone;
            $process = new Process([PHP_BINARY, base_path('tests/Support/mysql_conversation_creation_worker.php'),
                $run, (string) ($worker === 1 ? $secondInstance->id : $instance->id), $workerPhone,
                (string) $worker, (string) $count, $isolation, $mode, $variant], base_path());
            $process->setTimeout(45);
            $process->start();
            $processes[] = $process;
        }
        $responses = [];
        foreach ($processes as $worker => $process) {
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            $response = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $responses[] = $response;
            $expected = ($variant === 'rollback' && $worker === 0) || $variant === 'timeout' ? 500 : 200;
            $this->assertSame($expected, $response['status'], json_encode([$isolation, $mode, $provider, $variant, $responses]));
            $this->assertTrue($response['barrier']);
        }
        $holder?->rollBack();
        if ($variant === 'deadlock') {
            $statuses = array_column($responses, 'status');
            sort($statuses);
            $this->assertSame([200, 200], $statuses);
            $this->assertGreaterThanOrEqual(3, array_sum(array_column($responses, 'transaction_attempts')));
        }
        if ($variant === 'timeout') {
            $this->assertSame(3, $responses[0]['transaction_attempts']);
        }
        if (in_array($variant, ['rollback', 'timeout'], true)) {
            $failedWorker = 0;
            $retryPhone = $phone;
            $retry = new Process([PHP_BINARY, base_path('tests/Support/mysql_conversation_creation_worker.php'),
                $run, (string) $instance->id, $retryPhone, (string) $failedWorker, '1', $isolation, $mode, 'retry'], base_path());
            $retry->mustRun();
            $this->assertSame(200, json_decode($retry->getOutput(), true, flags: JSON_THROW_ON_ERROR)['status']);
        }
        $conversations = Conversation::whereIn('organization_id', $tenantIds)->get();
        $expectedConversations = in_array($variant, ['different_channel', 'different_contact', 'different_tenant', 'old_closed', 'deadlock'], true) ? 2 : 1;
        $this->assertCount($expectedConversations, $conversations, $variant);
        if ($variant === 'observed_identity') {
            $this->assertSame($instance->id, $conversations->sole()->whatsapp_instance_id);
            $this->assertSame('5511000000001', $conversations->sole()->metadata['channel_phone_number']);
            $this->assertSame('5511000000001', $instance->fresh()->phone_number);
            $this->assertTrue($instance->fresh()->settings['evolution_phone_identity_mismatch']);
        }
        if ($variant === 'different_tenant') {
            foreach ($tenantIds as $tenantId) {
                $this->assertSame(1, $conversations->where('organization_id', $tenantId)->count());
            }
        }
        if (in_array($variant, ['open', 'reopen'], true)) {
            $this->assertSame($previous->id, $conversations->first()->id);
        }
        if ($newDepartment !== null) {
            $this->assertSame($newDepartment->id, $previous->fresh()->current_department_id);
            $this->assertSame($newOwner->id, $previous->fresh()->assigned_user_id);
        }
        $expectedInbounds = $variant === 'duplicate' ? 1 : $count;
        $this->assertSame($expectedInbounds, ConversationMessage::whereIn('organization_id', $tenantIds)->where('direction', 'inbound')->count(), $variant);
        for ($pass = 0; $pass < 8; $pass++) {
            $events = DomainEvent::whereIn('organization_id', $tenantIds)->where('status', 'pending')->orderBy('id')->get();
            if ($events->isEmpty()) {
                break;
            }
            foreach ($events as $event) {
                $this->app->call([new ProcessDomainEvent($event->id, $event->organization_id), 'handle']);
            }
        }
        $menus = ConversationMessage::whereIn('organization_id', $tenantIds)->where('direction', 'outbound')->where('payload->source', 'department_selection')->count();
        $expectedMenus = in_array($variant, ['menu_off', 'external', 'internal', 'open', 'assignment'], true) ? 0
            : (in_array($variant, ['different_channel', 'different_contact', 'different_tenant', 'deadlock'], true) ? 2 : 1);
        $this->assertSame($expectedMenus, $menus, $variant);
        $calls = DB::table('conversation_race_provider')->whereIn('message_id', ConversationMessage::whereIn('organization_id', $tenantIds)->select('id'))->count();
        if ($variant !== 'internal') {
            $this->assertSame($expectedMenus, $calls, $variant);
        }
        fwrite(STDOUT, json_encode(['isolation' => $isolation, 'mode' => $mode, 'provider' => $provider,
            'case' => $variant, 'conversations' => $conversations->count(), 'inbounds' => $expectedInbounds,
            'menus' => $menus, 'fake_calls' => $calls, 'workers' => $responses], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
