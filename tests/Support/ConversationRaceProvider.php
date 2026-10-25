<?php

namespace Tests\Support;

use App\Services\Messaging\Adapters\EvolutionAdapter;
use App\Services\Messaging\Adapters\MetaCloudApiAdapter;
use App\Services\Messaging\InboundMessageDTO;
use App\Services\Messaging\MediaReference;
use App\Services\Messaging\MessagingProvider;
use App\Services\Messaging\OutboundMessageDTO;
use App\Services\Messaging\ProviderMessageResult;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ConversationRaceProvider implements MessagingProvider
{
    public function __construct(private string $provider) {}

    public function key(): string
    {
        return $this->provider;
    }

    public function parseInbound(array $payload): InboundMessageDTO
    {
        return app($this->provider === 'evolution_go' ? EvolutionAdapter::class : MetaCloudApiAdapter::class)->parseInbound($payload);
    }

    public function shouldProcessInbound(InboundMessageDTO $message): bool
    {
        return true;
    }

    public function send(OutboundMessageDTO $message): ProviderMessageResult
    {
        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Provider called inside a database transaction.');
        }
        DB::table('conversation_race_provider')->insert(['message_id' => $message->metadata['message_id']]);

        return new ProviderMessageResult(true, 200, 'fake-race-'.$message->metadata['message_id']);
    }

    public function download(MediaReference $media): ?string
    {
        return null;
    }
}
