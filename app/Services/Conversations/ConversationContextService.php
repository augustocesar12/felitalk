<?php

namespace App\Services\Conversations;

use App\Models\Conversation;
use App\Models\ConversationContext;
use App\Models\ConversationTopic;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final readonly class ConversationContextService
{
    private const SOURCES = ['manual', 'rule', 'ai', 'legacy'];

    public function __construct(private TenantContext $tenantContext) {}

    public function start(Conversation $conversation, string $type, string $source = 'manual', array $metadata = []): ConversationContext
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $type = trim($type);
        $this->assertInput($type, $source);

        return DB::transaction(function () use ($conversation, $type, $source, $metadata): ConversationContext {
            ConversationContext::query()
                ->where('organization_id', $this->tenantContext->id())
                ->where('conversation_id', $conversation->id)
                ->where('status', 'active')
                ->update(['status' => 'ended', 'ended_at' => now()]);

            return ConversationContext::query()->create([
                'organization_id' => $this->tenantContext->id(),
                'conversation_id' => $conversation->id,
                'type' => $type,
                'status' => 'active',
                'source' => $source,
                'metadata' => $metadata,
                'started_at' => now(),
            ]);
        });
    }

    public function addTopic(
        Conversation $conversation,
        string $name,
        string $source = 'manual',
        ?float $confidence = null,
        ?ConversationContext $context = null,
        array $metadata = [],
    ): ConversationTopic {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $name = trim($name);
        $this->assertInput($name, $source);

        if ($context) {
            $this->tenantContext->assertOrganization((int) $context->organization_id);
            if ((int) $context->conversation_id !== (int) $conversation->id) {
                throw new InvalidArgumentException('The context does not belong to the conversation.');
            }
        }

        if ($confidence !== null && ($confidence < 0 || $confidence > 1)) {
            throw new InvalidArgumentException('Topic confidence must be between zero and one.');
        }

        return ConversationTopic::query()->create([
            'organization_id' => $this->tenantContext->id(),
            'conversation_id' => $conversation->id,
            'context_id' => $context?->id,
            'name' => $name,
            'source' => $source,
            'confidence' => $confidence,
            'started_at' => now(),
            'metadata' => $metadata,
        ]);
    }

    private function assertInput(string $value, string $source): void
    {
        if ($value === '' || ! in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Invalid generic conversation context input.');
        }
    }
}
