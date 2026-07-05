<?php

namespace App\Services\AI;

use App\Models\ApiUsageLog;
use App\Models\Conversation;
use App\Models\ConversationAttachmentOcrResult;
use App\Models\ConversationMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConversationSaleContextAiService
{
    private const MAX_ITEMS = [
        'mesa' => 10,
        'cadeira' => 20,
        'bingao' => 50,
    ];

    /**
     * @var array<string, array{input: float, output: float}>
     */
    private const MODEL_PRICING_PER_MILLION = [
        'gpt-5' => ['input' => 1.25, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'output' => 2.00],
        'gpt-5-nano' => ['input' => 0.05, 'output' => 0.40],
        'gpt-4.1' => ['input' => 2.00, 'output' => 8.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
        'gpt-4.1-nano' => ['input' => 0.10, 'output' => 0.40],
        'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
    ];

    /**
     * @var array<int, bool>
     */
    private array $scheduledConversationIds = [];

    public function isConfigured(): bool
    {
        return (bool) config('services.openai.sales_analysis_enabled', true)
            && filled(config('services.openai.api_key'));
    }

    /**
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>, source: string}|null
     */
    public function cachedSummary(Conversation $conversation): ?array
    {
        $metadata = $conversation->metadata ?? [];
        $analysis = $metadata['sale_ai_analysis'] ?? null;

        if (! is_array($analysis) || ! $this->isCacheFresh($conversation, $analysis)) {
            return null;
        }

        return $this->normalizeSummaryPayload($analysis, 'ai');
    }

    public function hasFreshCachedSummary(Conversation $conversation): bool
    {
        return $this->cachedSummary($conversation) !== null;
    }

    public function refreshIfStale(Conversation $conversation): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        $metadata = $conversation->metadata ?? [];
        $analysis = $metadata['sale_ai_analysis'] ?? null;

        if (is_array($analysis) && $this->isCacheFresh($conversation, $analysis)) {
            return;
        }

        if (($this->scheduledConversationIds[$conversation->id] ?? false) === true) {
            return;
        }

        $this->scheduledConversationIds[$conversation->id] = true;

        \App\Jobs\ProcessConversationSaleAnalysis::dispatch($conversation->id)->afterResponse();
    }

    /**
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>, source: string}|null
     */
    public function analyzeAndStore(Conversation $conversation, bool $force = false): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $conversation->loadMissing([
            'contact',
            'currentDepartment',
            'messages.senderUser',
            'messages.attachments.ocrResult',
            'attachments.ocrResult',
        ]);

        $metadata = $conversation->metadata ?? [];
        $existing = $metadata['sale_ai_analysis'] ?? null;

        if (! $force && is_array($existing) && $this->isCacheFresh($conversation, $existing)) {
            return $this->normalizeSummaryPayload($existing, 'ai');
        }

        $messages = $this->eligibleMessages($conversation);

        if ($messages->isEmpty()) {
            return null;
        }

        $requestPayload = $this->buildRequestPayload($conversation, $messages);

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.openai.api_key'))
                ->acceptJson()
                ->timeout((int) config('services.openai.timeout', 20))
                ->post('responses', $requestPayload);

            if ($response->failed()) {
                Log::warning('OpenAI sale context analysis request failed.', [
                    'conversation_id' => $conversation->id,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);

                return null;
            }

            $json = $response->json();
            $outputText = $this->extractOutputText(is_array($json) ? $json : []);
            $decoded = $this->parseJsonOutput($outputText);
            $normalized = $this->normalizeSummaryPayload($decoded, 'ai');
            $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
            $model = (string) ($json['model'] ?? $this->model());

            $metadata['sale_ai_analysis'] = [
                'items' => $normalized['items'],
                'summary' => $normalized['summary'],
                'evidence' => $normalized['evidence'],
                'confidence' => is_numeric($decoded['confidence'] ?? null) ? round((float) $decoded['confidence'], 2) : null,
                'last_message_id' => $this->latestMessageId($conversation),
                'latest_ocr_result_id' => $this->latestCompletedOcrResultId($conversation),
                'generated_at' => now()->toIso8601String(),
                'model' => $model,
            ];

            $conversation->forceFill([
                'metadata' => $metadata,
            ])->save();

            ApiUsageLog::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'user_id' => null,
                'provider' => 'openai',
                'feature' => 'sale_context_analysis',
                'model' => $model,
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
                'estimated_cost_usd' => $this->estimateCostUsd(
                    $model,
                    (int) ($usage['input_tokens'] ?? 0),
                    (int) ($usage['output_tokens'] ?? 0)
                ),
                'currency' => 'USD',
                'metadata' => [
                    'response_id' => $json['id'] ?? null,
                    'summary_preview' => mb_substr($normalized['summary'], 0, 180),
                    'result' => $normalized['summary'] !== '' ? 'success' : 'empty_output',
                ],
            ]);

            return $normalized;
        } catch (Throwable $exception) {
            Log::warning('OpenAI sale context analysis threw exception.', [
                'conversation_id' => $conversation->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    private function eligibleMessages(Conversation $conversation): Collection
    {
        return $conversation->messages
            ->filter(fn (ConversationMessage $message) => $message->deleted_at === null)
            ->reject(fn (ConversationMessage $message) => $message->sender_type === 'system')
            ->filter(function (ConversationMessage $message) {
                $body = trim((string) $message->body);

                return $body !== '' || $message->attachments->isNotEmpty();
            })
            ->take(-40)
            ->values();
    }

    private function buildRequestPayload(Conversation $conversation, Collection $messages): array
    {
        $payload = [
            'model' => $this->model(),
            'text' => [
                'verbosity' => 'low',
            ],
            'input' => [
                [
                    'role' => 'system',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => implode("\n", [
                                'Voce analisa conversas de vendas no WhatsApp em portugues do Brasil.',
                                'Leia todo o contexto enviado e identifique apenas o que foi efetivamente comprado pelo cliente neste atendimento.',
                                'Considere pedidos, ajustes, complementos, numero de mesa como referencia e comprovantes OCR quando aparecerem.',
                                'Nao some cardapios, tabelas de preco, mensagens automaticas nem informacoes institucionais como se fossem compra.',
                                'Mesa de 5 lugares significa 1 mesa e 1 cadeira adicional; mesa 65 significa numero da mesa, nao quantidade.',
                                'Responda somente com JSON valido neste formato:',
                                '{"items":{"mesa":0,"cadeira":0,"bingao":0},"summary":"","evidence":[""],"confidence":0.0}',
                            ]),
                        ],
                    ],
                ],
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $this->buildConversationPrompt($conversation, $messages),
                        ],
                    ],
                ],
            ],
            'max_output_tokens' => 260,
        ];

        if (str_starts_with($this->model(), 'gpt-5')) {
            $payload['reasoning'] = [
                'effort' => 'minimal',
            ];
        }

        return $payload;
    }

    /**
     * @param Collection<int, ConversationMessage> $messages
     */
    private function buildConversationPrompt(Conversation $conversation, Collection $messages): string
    {
        $lines = [
            'Atendimento atual ID: ' . $conversation->id,
            'Cliente: ' . ($conversation->contact?->name ?: 'Nao identificado'),
            'Telefone: ' . ($conversation->contact?->phone ?: '-'),
            'Departamento: ' . ($conversation->currentDepartment?->name ?: '-'),
            'Transcricao completa relevante do atendimento:',
        ];

        foreach ($messages as $message) {
            $lines[] = '- ' . $this->messageActorLabel($message) . ': ' . $this->messageContentLabel($message);
        }

        return implode("\n", $lines);
    }

    private function messageActorLabel(ConversationMessage $message): string
    {
        return match ($message->sender_type) {
            'contact' => 'Cliente',
            'requester' => 'Cliente',
            'attendant' => $message->senderUser?->name ? 'Atendente ' . $message->senderUser->name : 'Atendente',
            default => $message->senderUser?->name ?: 'Sistema',
        };
    }

    private function messageContentLabel(ConversationMessage $message): string
    {
        $body = trim((string) $message->body);
        $parts = [];

        if ($body !== '') {
            $parts[] = $body;
        }

        foreach ($message->attachments as $attachment) {
            $label = $attachment->display_name ?: $attachment->original_name ?: ('Anexo #' . $attachment->id);
            $ocrText = trim((string) ($attachment->ocrResult?->raw_text ?? ''));

            $parts[] = 'Anexo: ' . $label;

            if ($ocrText !== '') {
                $parts[] = 'OCR do anexo: ' . preg_replace('/\s+/', ' ', mb_substr($ocrText, 0, 280));
            }
        }

        return implode(' | ', array_filter($parts)) ?: '[sem texto]';
    }

    private function isCacheFresh(Conversation $conversation, array $analysis): bool
    {
        return (int) ($analysis['last_message_id'] ?? 0) >= $this->latestMessageId($conversation)
            && (int) ($analysis['latest_ocr_result_id'] ?? 0) >= $this->latestCompletedOcrResultId($conversation);
    }

    private function latestMessageId(Conversation $conversation): int
    {
        return (int) $conversation->messages->max('id');
    }

    private function latestCompletedOcrResultId(Conversation $conversation): int
    {
        return (int) $conversation->attachments
            ->map(fn ($attachment) => $attachment->ocrResult)
            ->filter(fn ($ocrResult) => $ocrResult?->status === ConversationAttachmentOcrResult::STATUS_COMPLETED)
            ->max('id');
    }

    private function extractOutputText(array $payload): string
    {
        $direct = trim((string) ($payload['output_text'] ?? ''));

        if ($direct !== '') {
            return $direct;
        }

        foreach (($payload['output'] ?? []) as $item) {
            foreach (($item['content'] ?? []) as $content) {
                $text = trim((string) ($content['text'] ?? ''));

                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJsonOutput(string $output): array
    {
        $trimmed = trim($output);
        $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;
        $decoded = json_decode($trimmed, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $trimmed, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [
            'items' => [],
            'summary' => '',
            'evidence' => [],
            'confidence' => null,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{items: array<string, int>, summary: string, evidence: array<int, string>, source: string}
     */
    private function normalizeSummaryPayload(array $payload, string $source): array
    {
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $items = [];

        foreach (['mesa', 'cadeira', 'bingao'] as $key) {
            $quantity = is_numeric($rawItems[$key] ?? null) ? (int) $rawItems[$key] : 0;
            $quantity = max(0, min($quantity, self::MAX_ITEMS[$key]));

            if ($quantity > 0) {
                $items[$key] = $quantity;
            }
        }

        $evidence = collect($payload['evidence'] ?? [])
            ->filter(fn ($line) => is_string($line) && trim($line) !== '')
            ->map(fn ($line) => trim((string) preg_replace('/\s+/', ' ', $line)))
            ->take(3)
            ->values()
            ->all();

        $summary = trim((string) ($payload['summary'] ?? ''));

        if ($summary === '' && $items !== []) {
            $labels = [
                'mesa' => ['Mesa', 'Mesas'],
                'cadeira' => ['Cadeira', 'Cadeiras'],
                'bingao' => ['Bingao', 'Bingoes/cartelas'],
            ];

            $parts = [];

            foreach ($items as $key => $quantity) {
                $parts[] = $quantity . ' ' . ($labels[$key][$quantity === 1 ? 0 : 1] ?? $key);
            }

            $summary = implode(', ', $parts);
        }

        return [
            'items' => $items,
            'summary' => $summary,
            'evidence' => $evidence,
            'source' => $source,
        ];
    }

    private function model(): string
    {
        return (string) config('services.openai.sales_analysis_model', config('services.openai.model', 'gpt-5-nano'));
    }

    private function baseUrl(): string
    {
        return (string) config('services.openai.base_url', 'https://api.openai.com/v1');
    }

    private function estimateCostUsd(string $model, int $inputTokens, int $outputTokens): float
    {
        $pricing = self::MODEL_PRICING_PER_MILLION[$model] ?? null;

        if ($pricing === null) {
            return 0.0;
        }

        return round(
            (($inputTokens / 1_000_000) * $pricing['input'])
            + (($outputTokens / 1_000_000) * $pricing['output']),
            6
        );
    }
}
