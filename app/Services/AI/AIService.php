<?php

namespace App\Services\AI;

use App\Data\AI\AIRequest;
use App\Models\ApiUsageLog;
use App\Models\Conversation;
use App\Models\ConversationTopic;
use App\Models\User;
use App\Services\Messaging\DomainEventBus;
use RuntimeException;
use Throwable;

final class AIService
{
    public function __construct(
        private readonly AIProviderRegistry $providers,
        private readonly AIFeaturePolicy $policy,
        private readonly PromptCatalog $prompts,
        private readonly AIPrivacyMinimizer $privacy,
        private readonly DomainEventBus $events,
    ) {}

    public function summarizeConversation(Conversation $conversation, ?User $actor = null): array
    {
        return $this->run($conversation, 'summary', $actor);
    }

    public function classifyIntent(Conversation $conversation, ?User $actor = null): array
    {
        return $this->run($conversation, 'intent', $actor);
    }

    public function detectTopic(Conversation $conversation, ?User $actor = null): array
    {
        return $this->run($conversation, 'topic', $actor);
    }

    public function suggestReply(Conversation $conversation, ?User $actor = null): array
    {
        return $this->run($conversation, 'reply', $actor);
    }

    public function detectOpportunity(Conversation $conversation, ?User $actor = null): array
    {
        return $this->run($conversation, 'opportunity', $actor);
    }

    private function run(Conversation $conversation, string $feature, ?User $actor): array
    {
        $conversation->loadMissing('organization');
        $this->policy->assertAllowed($conversation->organization, $feature);
        $definition = $this->prompts->for($feature);
        $input = $this->privacy->conversationInput($conversation);
        if ($input === '') {
            throw new RuntimeException('Não há mensagens suficientes para analisar.');
        }
        $started = hrtime(true);
        try {
            $result = $this->providers->get()->generate(new AIRequest($feature, $definition['prompt'], $input, $definition['schema']));
            $this->validate($result->output, $definition['schema']);
            $latency = max(1, (int) round((hrtime(true) - $started) / 1e6));
            $cost = $this->cost($result->model, $result->inputTokens, $result->outputTokens);
            ApiUsageLog::query()->create([
                'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
                'user_id' => $actor?->id, 'provider' => $result->provider, 'feature' => 'ai_'.$feature,
                'model' => $result->model, 'input_tokens' => $result->inputTokens, 'output_tokens' => $result->outputTokens,
                'total_tokens' => $result->inputTokens + $result->outputTokens, 'estimated_cost_usd' => $cost, 'currency' => 'USD',
                'metadata' => ['status' => 'success', 'latency_ms' => $latency, 'prompt_version' => PromptCatalog::VERSION, 'response_id' => $result->responseId],
            ]);
            $this->persistSuggestion($conversation, $feature, $result->output);
            $this->emit($conversation, $feature, $result->output, $result->responseId);

            return [...$result->output, '_meta' => ['provider' => $result->provider, 'model' => $result->model, 'latency_ms' => $latency, 'estimated_cost_usd' => $cost]];
        } catch (Throwable $exception) {
            ApiUsageLog::query()->create([
                'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
                'user_id' => $actor?->id, 'provider' => (string) config('ai.default_provider', 'openai'),
                'feature' => 'ai_'.$feature, 'model' => null, 'metadata' => ['status' => 'failed', 'latency_ms' => max(1, (int) round((hrtime(true) - $started) / 1e6)), 'error' => $exception::class, 'prompt_version' => PromptCatalog::VERSION],
            ]);
            throw $exception;
        }
    }

    private function validate(array $output, array $schema): void
    {
        foreach ($schema as $field => $type) {
            if (! array_key_exists($field, $output)) {
                throw new RuntimeException('AI structured output is missing '.$field.'.');
            }
            $valid = match ($type) {
                'string' => is_string($output[$field]) && trim($output[$field]) !== '', 'number' => is_numeric($output[$field]) && (float) $output[$field] >= 0 && (float) $output[$field] <= 1, 'boolean' => is_bool($output[$field]), default => false
            };
            if (! $valid) {
                throw new RuntimeException('AI structured output has invalid '.$field.'.');
            }
        }
    }

    private function persistSuggestion(Conversation $conversation, string $feature, array $output): void
    {
        $metadata = $conversation->metadata ?? [];
        $metadata['ai_'.$feature.'_suggestion'] = ['data' => $output, 'generated_at' => now()->toISOString(), 'human_confirmation_required' => in_array($feature, ['reply', 'opportunity'], true)];
        $updates = ['metadata' => $metadata];
        if ($feature === 'summary') {
            $updates['ai_summary'] = $output['summary'];
        }
        $conversation->forceFill($updates)->save();
        if ($feature === 'topic') {
            ConversationTopic::query()->create([
                'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
                'name' => mb_substr($output['topic'], 0, 120), 'source' => 'ai', 'confidence' => $output['confidence'],
                'started_at' => now(), 'metadata' => ['suggested' => true, 'human_confirmation_required' => true],
            ]);
        }
    }

    private function emit(Conversation $conversation, string $feature, array $output, ?string $responseId): void
    {
        $event = match ($feature) {
            'summary' => 'ai.summary_generated', 'intent' => 'ai.intent_detected', 'opportunity' => 'ai.opportunity_suggested', default => null
        };
        if (! $event) {
            return;
        }
        try {
            $this->events->record($conversation->organization_id, $conversation->id, $event, ['result' => $output], 'ai:'.($responseId ?: sha1(json_encode($output))));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function cost(string $model, int $input, int $output): float
    {
        $pricing = config('ai.pricing_per_million.'.$model);
        if (! is_array($pricing)) {
            return 0.0;
        }

        return round(($input / 1_000_000) * $pricing['input'] + ($output / 1_000_000) * $pricing['output'], 6);
    }
}
