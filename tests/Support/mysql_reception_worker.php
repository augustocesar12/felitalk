<?php

use App\Models\ConversationMessage;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\ProviderMessageResult;
use App\Services\WhatsApp\DepartmentSelectionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (getenv('RECEPTION_MYSQL_CONCURRENCY') !== '1' || DB::getDatabaseName() !== 'felitalk_reception_test') {
    throw new RuntimeException('Disposable reception schema opt-in required.');
}
[$script, $inboundId, $run, $worker, $mode] = $argv;
config(['event_engine.enabled' => false, 'message_governor.enabled' => $mode === 'enforce',
    'message_governor.shadow_enabled' => $mode === 'shadow']);
$app->instance(MessagingProviderRegistry::class, new MessagingProviderRegistry([
    new class($run, $worker) implements MessagingProvider
    {
        public function __construct(private string $run, private string $worker) {}

        public function key(): string
        {
            return 'evolution_go';
        }

        public function parseInbound(array $payload): InboundMessageDTO
        {
            throw new RuntimeException('Unused');
        }

        public function shouldProcessInbound(InboundMessageDTO $message): bool
        {
            return true;
        }

        public function send(OutboundMessageDTO $message): ProviderMessageResult
        {
            DB::table('reception_provider_probe')->insert(['run_id' => $this->run,
                'worker' => $this->worker, 'message_id' => $message->metadata['message_id']]);

            return new ProviderMessageResult(true, 200, 'fake-reception-'.$this->worker);
        }

        public function download(MediaReference $media): ?string
        {
            return null;
        }
    },
]));
$inbound = ConversationMessage::findOrFail((int) $inboundId);
$conversation = $inbound->conversation;
// Both independent processes retain the same unprompted snapshot before release.
$conversation->loadMissing(['contact', 'whatsappInstance', 'organization.departments']);
DB::table('reception_worker_barrier')->insert(['run_id' => $run, 'worker' => $worker]);
$deadline = microtime(true) + 15;
while (DB::table('reception_worker_barrier')->where('run_id', $run)->count() !== 2) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Reception barrier timed out');
    }
    usleep(10_000);
}
$app->make(DepartmentSelectionService::class)->handleIncomingMessage($conversation, $inbound);
echo json_encode(['worker' => $worker, 'mode' => $mode,
    'outbound_ids' => $conversation->messages()->where('direction', 'outbound')->pluck('id')->all()]);
