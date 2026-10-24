<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\ConversationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\Support\GovernorScopeFixture;
use Tests\TestCase;

/** No RefreshDatabase transaction: independent processes need committed fixtures. */
class FirstContactReceptionMySqlTest extends TestCase
{
    public function test_two_stale_workers_present_the_same_initial_menu_once_including_governor_off(): void
    {
        if (getenv('RECEPTION_MYSQL_CONCURRENCY') !== '1') {
            $this->markTestSkipped('Requires explicit disposable MySQL opt-in.');
        }
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertSame('felitalk_reception_test', DB::getDatabaseName());
        $this->assertFalse(Schema::hasTable('migrations'), 'Refusing an existing schema.');
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]));
        Schema::create('reception_worker_barrier', function (Blueprint $table): void {
            $table->string('run_id', 32);
            $table->string('worker', 16);
            $table->unique(['run_id', 'worker']);
        });
        Schema::create('reception_provider_probe', function (Blueprint $table): void {
            $table->id();
            $table->string('run_id', 32);
            $table->string('worker', 16);
            $table->unsignedBigInteger('message_id');
        });
        foreach (['off', 'shadow', 'enforce'] as $mode) {
            $run = bin2hex(random_bytes(8));
            $organization = Organization::create(['name' => 'Race '.$run, 'is_active' => true, 'plan' => 'pro']);
            Department::create(['organization_id' => $organization->id, 'name' => 'Public', 'slug' => 'public-'.$run,
                'is_active' => true, 'is_public_entry' => true, 'is_default' => true]);
            $instance = WhatsappInstance::create(['organization_id' => $organization->id, 'name' => 'Race',
                'instance_key' => 'race-'.$run, 'provider' => 'evolution_go', 'status' => 'connected',
                'is_active' => true, 'base_url' => 'https://provider.example.test', 'api_key' => 'fake-only']);
            GovernorScopeFixture::enableAll($organization, $instance);
            $contact = Contact::create(['organization_id' => $organization->id, 'name' => 'Synthetic',
                'phone' => '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT), 'is_active' => true]);
            $conversation = app(ConversationService::class)->findOrCreateForIncomingMessage($contact, $instance,
                ['body' => 'Ola', 'received_at' => now()]);
            $this->assertTrue((bool) data_get($conversation->metadata, 'awaiting_department_selection'));
            $workers = [];
            foreach (['one', 'two'] as $worker) {
                $inbound = $conversation->messages()->create(['organization_id' => $organization->id,
                    'whatsapp_instance_id' => $instance->id, 'direction' => 'inbound', 'sender_type' => 'contact',
                    'message_type' => 'text', 'body' => 'Ola '.$worker, 'status' => 'received']);
                $process = new Process([PHP_BINARY, base_path('tests/Support/mysql_reception_worker.php'),
                    (string) $inbound->id, $run, $worker, $mode]);
                $process->setTimeout(30);
                $process->start();
                $workers[] = $process;
            }
            foreach ($workers as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput().' '.$process->getOutput());
            }
            $this->assertSame(2, $conversation->messages()->where('direction', 'inbound')->count());
            $this->assertSame(1, $conversation->messages()->where('direction', 'outbound')->count(), $mode);
            $this->assertSame('sent', $conversation->messages()->where('direction', 'outbound')->value('status'));
            $this->assertSame(1, DB::table('reception_provider_probe')->where('run_id', $run)->count(), $mode);
            $this->assertNotNull(data_get($conversation->fresh()->metadata, 'department_selection_prompted_at'));
            fwrite(STDERR, 'RECEPTION_MYSQL '.json_encode(['mode' => $mode, 'workers' => 2,
                'inbounds' => 2, 'outbound_intents' => 1, 'fake_provider_calls' => 1]).PHP_EOL);
        }
    }
}
