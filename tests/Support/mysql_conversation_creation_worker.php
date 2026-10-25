<?php

use App\Models\WhatsappInstance;
use App\Services\Messaging\MessagingProviderRegistry;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ConversationRaceProvider;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('G04A3_MYSQL') !== '1' || DB::getDatabaseName() !== 'felitalk_g04a3'
    || config('database.connections.mysql.host') !== '127.0.0.1') {
    throw new RuntimeException('Disposable loopback MySQL opt-in required.');
}
[$script, $run, $instanceId, $phone, $worker, $count, $isolation, $mode, $variant] = $argv;
if (! in_array($isolation, ['REPEATABLE READ', 'READ COMMITTED'], true)) {
    throw new RuntimeException('Invalid isolation');
}
DB::statement('SET SESSION TRANSACTION ISOLATION LEVEL '.$isolation);
DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
config(['event_engine.enabled' => true, 'message_governor.enabled' => $mode === 'enforce',
    'message_governor.shadow_enabled' => $mode === 'shadow', 'services.evolution_go.webhook_secret' => 'race-test-only',
    'database.connections.race_barrier' => config('database.connections.mysql')]);
Queue::fake();
Http::preventStrayRequests();
$app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([
    new ConversationRaceProvider('evolution_go'), new ConversationRaceProvider('whatsapp_cloud_api'),
]));
$waited = false;
$lockMs = 0.0;
$resolutionStart = null;
$resolutionMs = null;
$transactionStart = null;
$transactionMs = null;
$transactionAttempts = 0;
Event::listen(TransactionBeginning::class, function ($event) use (&$transactionStart, &$transactionAttempts): void {
    if ($event->connection->transactionLevel() === 1 && $event->connectionName !== 'race_barrier') {
        $transactionStart = microtime(true);
        $transactionAttempts++;
    }
});
Event::listen(TransactionCommitted::class, function ($event) use (&$transactionStart, &$transactionMs): void {
    if ($event->connection->transactionLevel() === 0 && $transactionStart !== null && $event->connectionName !== 'race_barrier') {
        $transactionMs = (microtime(true) - $transactionStart) * 1000;
    }
});
$deadlockInjected = false;
DB::listen(function (QueryExecuted $query) use (&$waited, &$lockMs, &$resolutionStart, &$resolutionMs, &$deadlockInjected, $run, $worker, $count, $variant): void {
    if ($query->connectionName === 'race_barrier') {
        return;
    }
    $sql = strtolower($query->sql);
    if (str_contains($sql, '`contacts`') && str_contains($sql, 'for update')) {
        $lockMs += $query->time;
        if ($variant === 'deadlock' && ! $deadlockInjected) {
            $deadlockInjected = true;
            $barrier = DB::connection('race_barrier');
            $barrier->table('conversation_race_barrier')->insert(['run_id' => $run, 'worker' => 'lock'.$worker]);
            $deadline = microtime(true) + 10;
            while ($barrier->table('conversation_race_barrier')->where('run_id', $run)->where('worker', 'like', 'lock%')->count() < 2) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Deadlock barrier timed out.');
                }
                usleep(10_000);
            }
            // Test-only inverse lock order: force InnoDB to select a victim.
            DB::table('contacts')->where('organization_id', $query->bindings[0])
                ->where('id', '!=', $query->bindings[1])->lockForUpdate()->first();
        }
    }
    if ($resolutionStart !== null && $resolutionMs === null && str_starts_with($sql, 'insert into `conversation_messages`')) {
        $resolutionMs = (microtime(true) - $resolutionStart) * 1000;
    }
    if ($variant === 'rollback' && $worker === '0' && str_starts_with($sql, 'insert into `conversations`')) {
        DB::connection('race_barrier')->table('conversation_race_barrier')->insert(['run_id' => $run, 'worker' => 'rolled']);
        throw new RuntimeException('Injected rollback after conversation insert.');
    }
    // Before the serialization lock: both HTTP transactions acquire their
    // original snapshot here, even when the contact does not exist yet.
    if ($waited || ! str_starts_with($sql, 'select') || ! str_contains($sql, '`contacts`')) {
        return;
    }
    $waited = true;
    $barrier = DB::connection('race_barrier');
    if ($variant === 'assignment' && $worker === '0') {
        $conversation = $barrier->table('conversations')->latest('id')->first();
        $department = $barrier->table('departments')->where('organization_id', $conversation->organization_id)->where('is_default', false)->first();
        $owner = $barrier->table('users')->where('organization_id', $conversation->organization_id)->first();
        $barrier->table('conversations')->where('id', $conversation->id)->update([
            'current_department_id' => $department->id, 'assigned_user_id' => $owner->id, 'assigned_at' => now(),
        ]);
    }
    $barrier->table('conversation_race_barrier')->insertOrIgnore(['run_id' => $run, 'worker' => $worker]);
    $deadline = microtime(true) + 20;
    while ($barrier->table('conversation_race_barrier')->where('run_id', $run)->count() < (int) $count) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('HTTP worker barrier timed out.');
        }
        usleep(10_000);
    }
    if ($variant === 'rollback' && $worker === '1') {
        while (! $barrier->table('conversation_race_barrier')->where('run_id', $run)->where('worker', 'rolled')->exists()) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Rollback barrier timed out.');
            }
            usleep(10_000);
        }
    }
    $resolutionStart = microtime(true);
});
$instance = WhatsappInstance::findOrFail($instanceId);
$id = 'race-'.$run.'-'.($variant === 'duplicate' ? 'same' : $worker);
$body = $variant === 'internal' ? '/interno' : 'Ola';
if ($instance->provider === 'whatsapp_cloud_api') {
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => [
        'metadata' => ['phone_number_id' => $instance->cloudApiPhoneNumberId()],
        'contacts' => [['profile' => ['name' => 'Synthetic'], 'wa_id' => $phone]],
        'messages' => [['from' => $phone, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $body]]],
    ]]]]]];
    $path = '/webhooks/whatsapp-cloud-api';
    $headers = ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', json_encode($payload), 'race-secret')];
} else {
    $payload = ['instance' => $instance->instance_key, 'data' => [
        'key' => ['id' => $id, 'remoteJid' => $phone.'@s.whatsapp.net', 'fromMe' => false],
        'pushName' => 'Synthetic', 'message' => ['conversation' => $body],
    ]];
    $path = '/webhooks/evolution-go';
    $headers = ['HTTP_X_WEBHOOK_SECRET' => 'race-test-only'];
}
$kernel = app(Illuminate\Contracts\Http\Kernel::class);
$request = Request::create($path, 'POST', [], [], [], array_merge($headers, [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
]), json_encode($payload));
$start = microtime(true);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'barrier' => $waited,
    'body' => json_decode($response->getContent(), true), 'lock_ms' => round($lockMs, 2),
    'resolution_ms' => $resolutionMs === null ? null : round($resolutionMs, 2),
    'transaction_ms' => $transactionMs === null ? null : round($transactionMs, 2),
    'transaction_attempts' => $transactionAttempts,
    'request_ms' => round((microtime(true) - $start) * 1000, 2)], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response);
