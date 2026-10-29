<?php

use App\Models\ConversationMessage;
use App\Services\Messaging\DeterministicMessageGovernor;
use App\Services\Messaging\GovernorDecision;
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
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[$script, $messageId, $runId, $worker] = $argv;
config([
    'event_engine.enabled' => false,
    'message_governor.enabled' => true,
    'message_governor.shadow_enabled' => false,
]);
if (getenv('G04_SCOPE_MODE')) {
    config(['message_governor.enabled' => getenv('G04_SCOPE_MODE') === 'enforce',
        'message_governor.shadow_enabled' => getenv('G04_SCOPE_MODE') === 'shadow']);
}

$app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([
    new class($runId, $worker) implements MessagingProvider
    {
        public function __construct(private string $runId, private string $worker) {}

        public function key(): string
        {
            return 'evolution_go';
        }

        public function parseInbound(array $payload): InboundMessageDTO
        {
            throw new RuntimeException('Not used.');
        }

        public function shouldProcessInbound(InboundMessageDTO $message): bool
        {
            return true;
        }

        public function send(OutboundMessageDTO $message): ProviderMessageResult
        {
            if (getenv('G02B_CRASH_IN_PROVIDER') === '1') {
                exit(0);
            }
            DB::table('g02b_provider_probe')->insert([
                'run_id' => $this->runId, 'message_id' => $message->metadata['message_id'],
                'worker' => $this->worker, 'created_at' => now(),
            ]);

            return new ProviderMessageResult(ok: true, status: 200, providerMessageId: 'fake-'.$this->worker);
        }

        public function download(MediaReference $media): ?string
        {
            return null;
        }
    },
]));
$real = $app->make(DeterministicMessageGovernor::class);
$app->instance(MessageGovernor::class, new class($real, $runId, $worker) implements MessageGovernor
{
    private bool $waited = false;

    public function __construct(private DeterministicMessageGovernor $real, private string $runId, private string $worker) {}

    public function evaluate(OutboundMessageIntent $intent): GovernorDecision
    {
        $decision = $this->real->evaluate($intent);
        if (! $this->waited && getenv('G02B_SKIP_BARRIER') !== '1') {
            $this->waited = true;
            DB::table('g02b_worker_barrier')->insert(['run_id' => $this->runId, 'worker' => $this->worker]);
            $deadline = microtime(true) + 15;
            while (DB::table('g02b_worker_barrier')->where('run_id', $this->runId)->count() < 2) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Concurrent worker barrier timed out.');
                }
                usleep(20_000);
            }
            if (getenv('G02B_MANUAL_RELEASE') === '1') {
                while (DB::table('g02b_worker_release')->where('run_id', $this->runId)->count() < 1) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Concurrent worker release timed out.');
                    }
                    usleep(20_000);
                }
            }
        }

        return $decision;
    }
});

$message = ConversationMessage::query()->findOrFail((int) $messageId);
if (getenv('G04_INVALID_FEEDBACK') === '1') {
    DB::table('g02b_worker_barrier')->insert(['run_id' => $runId, 'worker' => $worker]);
    $deadline = microtime(true) + 15;
    while (DB::table('g02b_worker_barrier')->where('run_id', $runId)->count() < 2) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Feedback producer barrier timed out.');
        }
        usleep(20_000);
    }
    $app->make(TenantContext::class)->run((int) $message->organization_id, function () use ($app, $message): void {
        $app->make(DepartmentSelectionService::class)->handleIncomingMessage($message->conversation, $message);
    });
    echo json_encode(['producer' => $worker, 'completed' => true], JSON_THROW_ON_ERROR);
    exit(0);
}
if (getenv('G02E_GENERATE_MENU') === '1') {
    $message = $app->make(OutboundIntentService::class)->createSystemText(
        $message->conversation,
        ($worker === 'one' ? '' : "Opcao invalida.\n\n")."1. Service\nResponda com o numero.",
        OutboundMessageSource::Automation,
        OutboundMessagePurpose::Routing,
        ['source' => 'department_selection', 'event_type' => $worker === 'one'
            ? 'department_selection.prompted' : 'department_selection.invalid', 'trigger_message_id' => $message->id],
    );
}
$startedAt = microtime(true);
$app->make(TenantContext::class)->run((int) $message->organization_id, function () use ($app, $message): void {
    $app->make(OutboundDispatchService::class)->dispatch($message);
});
echo json_encode([
    'message_id' => $message->id,
    'status' => $message->fresh()->status,
    'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
], JSON_THROW_ON_ERROR);
