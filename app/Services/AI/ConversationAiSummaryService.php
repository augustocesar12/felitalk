<?php

namespace App\Services\AI;

use App\Models\ApiUsageLog;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\AutomationSettingsService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ConversationAiSummaryService
{
    public function __construct(
        private readonly AutomationSettingsService $automationSettingsService,
    ) {
    }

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

    public function refreshForConversation(Conversation $conversation, ?User $actor = null, string $trigger = 'transfer'): ?string
    {
        $settings = $this->resolveAiSettings($conversation->whatsappInstance);

        if (! $this->isEnabled($settings) || $settings['trigger'] !== 'on_transfer') {
            return $conversation->ai_summary;
        }

        $conversation->loadMissing([
            'contact',
            'requesterUser',
            'currentDepartment',
            'messages.senderUser',
            'messages.attachments',
        ]);

        $messages = $this->eligibleMessages($conversation);
        $latestMessageId = (int) ($messages->last()?->id ?? 0);
        $existingSummary = trim((string) ($conversation->ai_summary ?? ''));
        $metadata = $conversation->metadata ?? [];
        $lastSummarizedMessageId = (int) ($metadata['ai_summary_last_message_id'] ?? 0);

        if ($existingSummary !== '' && $latestMessageId > 0 && $lastSummarizedMessageId >= $latestMessageId) {
            return $existingSummary;
        }

        if ($messages->isEmpty()) {
            if ($existingSummary !== '') {
                return $existingSummary;
            }

            $fallback = trim((string) ($conversation->last_message ?? ''));

            if ($fallback === '') {
                return null;
            }

            $messages = collect([
                new ConversationMessage([
                    'sender_type' => 'contact',
                    'body' => $fallback,
                ]),
            ]);
        }

        $response = $this->requestSummary($conversation, $messages, $settings);

        if ($response === null) {
            return $existingSummary !== '' ? $existingSummary : null;
        }

        $usage = $response['usage'] ?? [];
        $model = (string) ($response['model'] ?? $settings['model']);
        $structured = $this->parseStructuredSummary((string) ($response['summary'] ?? ''));
        $summary = $structured['summary'];
        $sentiment = $structured['sentiment'];

        ApiUsageLog::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'user_id' => $actor?->id,
            'provider' => 'openai',
            'feature' => 'ai_summary',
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
                'trigger' => $trigger,
                'latest_message_id' => $latestMessageId,
                'response_id' => $response['response_id'] ?? null,
                'summary_preview' => mb_substr($summary, 0, 180),
                'sentiment' => $sentiment,
                'result' => $summary !== '' ? 'success' : 'empty_output',
            ],
        ]);

        if ($summary === '') {
            Log::warning('OpenAI conversation summary returned no usable text output.', [
                'conversation_id' => $conversation->id,
                'organization_id' => $conversation->organization_id,
                'model' => $model,
                'usage' => $usage,
                'response_id' => $response['response_id'] ?? null,
            ]);

            return $existingSummary !== '' ? $existingSummary : null;
        }

        $metadata['ai_summary_last_message_id'] = $latestMessageId;
        $metadata['ai_summary_generated_at'] = now()->toIso8601String();
        $metadata['ai_summary_model'] = $model;
        $metadata['ai_summary_trigger'] = $trigger;

        $conversation->forceFill([
            'ai_summary' => $summary,
            'ai_sentiment' => $sentiment,
            'metadata' => $metadata,
        ])->save();

        return $summary;
    }

    /**
     * @return array{enabled: bool, trigger: string, model: string, base_url: string, api_key: ?string, credential_source: string, ready: bool}
     */
    public function resolveAiSettings(?WhatsappInstance $instance): array
    {
        $resolved = $this->automationSettingsService->resolve($instance);
        $apiKey = filled($instance?->ai_api_key)
            ? (string) $instance->ai_api_key
            : (filled(config('services.openai.api_key')) ? (string) config('services.openai.api_key') : null);
        $baseUrl = filled($instance?->ai_base_url)
            ? (string) $instance->ai_base_url
            : (string) config('services.openai.base_url', 'https://api.openai.com/v1');

        return [
            'enabled' => (bool) ($resolved['ai_summary_enabled'] ?? false),
            'trigger' => (string) ($resolved['ai_summary_trigger'] ?? AutomationSettingsService::DEFAULT_AI_SUMMARY_TRIGGER),
            'model' => (string) ($resolved['ai_summary_model'] ?? config('services.openai.model', AutomationSettingsService::DEFAULT_AI_SUMMARY_MODEL)),
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'credential_source' => filled($instance?->ai_api_key) ? 'instance' : 'environment',
            'ready' => $apiKey !== null,
        ];
    }

    public function testConnection(?WhatsappInstance $instance): array
    {
        $settings = $this->resolveAiSettings($instance);

        if (! $this->isEnabled($settings)) {
            return [
                'ok' => false,
                'message' => 'A integracao de resumo por IA esta desativada nesta instancia ou a OPENAI_API_KEY nao foi configurada.',
            ];
        }

        try {
            Log::info('OpenAI test connection request prepared.', [
                'instance_id' => $instance?->id,
                'organization_id' => $instance?->organization_id,
                'base_url' => $settings['base_url'],
                'credential_source' => $settings['credential_source'],
                'raw_request' => [
                    'model' => $settings['model'],
                    'input' => 'Responda apenas: ok',
                    'max_output_tokens' => 20,
                ],
            ]);

            $response = Http::baseUrl($settings['base_url'])
                ->withToken((string) $settings['api_key'])
                ->acceptJson()
                ->timeout((int) config('services.openai.timeout', 20))
                ->post('responses', [
                    'model' => $settings['model'],
                    'input' => 'Responda apenas: ok',
                    'max_output_tokens' => 20,
                ]);

            if ($response->failed()) {
                Log::warning('OpenAI test connection failed response.', [
                    'instance_id' => $instance?->id,
                    'organization_id' => $instance?->organization_id,
                    'status' => $response->status(),
                    'raw_response' => $response->json() ?? $response->body(),
                ]);

                return [
                    'ok' => false,
                    'message' => 'A OpenAI retornou erro ao validar a conexao.',
                    'status' => $response->status(),
                ];
            }

            $json = $response->json();
            $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
            $model = (string) ($json['model'] ?? $settings['model']);

            if ($instance) {
                ApiUsageLog::query()->create([
                    'organization_id' => $instance->organization_id,
                    'conversation_id' => null,
                    'user_id' => null,
                    'provider' => 'openai',
                    'feature' => 'ai_summary_test',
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
                        'test_type' => 'connection',
                        'credential_source' => $settings['credential_source'],
                        'response_id' => $json['id'] ?? null,
                    ],
                ]);
            }

            Log::info('OpenAI test connection succeeded.', [
                'instance_id' => $instance?->id,
                'organization_id' => $instance?->organization_id,
                'model' => $model,
                'usage' => $usage,
                'credential_source' => $settings['credential_source'],
                'response_id' => $json['id'] ?? null,
                'raw_response' => $json,
            ]);

            return [
                'ok' => true,
                'message' => 'Conexao com a OpenAI validada com sucesso.',
                'model' => $model,
                'credential_source' => $settings['credential_source'],
            ];
        } catch (Throwable $exception) {
            Log::warning('OpenAI test connection failed.', [
                'instance_id' => $instance?->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'message' => 'Nao foi possivel validar a conexao com a OpenAI agora.',
            ];
        }
    }

    private function isEnabled(array $settings): bool
    {
        return (bool) ($settings['enabled'] ?? false) && filled($settings['api_key'] ?? null);
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    private function eligibleMessages(Conversation $conversation): Collection
    {
        $conversation->messages->each->loadMissing('attachments');

        return $conversation->messages
            ->filter(fn (ConversationMessage $message) => filled($message->body) || $message->attachments->isNotEmpty())
            ->reject(fn (ConversationMessage $message) => $message->sender_type === 'system')
            ->reject(function (ConversationMessage $message) {
                return in_array((string) ($message->payload['source'] ?? ''), [
                    'auto_reply',
                    'customer_department_transfer_notification',
                    'conversation_closure',
                    'ticket_status_update',
                    'ai_transfer_summary',
                ], true);
            })
            ->take(-18)
            ->values();
    }

    /**
     * @param Collection<int, ConversationMessage> $messages
     * @return array{summary: string, usage: array<string, mixed>, model: string}|null
     */
    private function requestSummary(Conversation $conversation, Collection $messages, array $settings): ?array
    {
        $payload = [
            'model' => (string) $settings['model'],
            'text' => [
                'verbosity' => 'low',
            ],
            'input' => [
                [
                    'role' => 'system',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => 'Voce resume atendimentos escolares em portugues do Brasil, com foco em pais, maes e responsaveis de alunos. Considere somente o atendimento atual enviado neste prompt. Priorize as ultimas 3 mensagens do cliente/solicitante, leve em conta respostas do atendente, status atual e mencoes de anexos. Nao use atendimentos anteriores do mesmo responsavel e nao invente informacoes. Responda em exatamente duas linhas simples: "Resumo: ..." com no maximo 240 caracteres, explicando de forma objetiva o que aconteceu e o proximo passo; e "Humor: ..." com um unico termo simples como preocupado, frustrado, irritado, confuso, calmo, ansioso ou satisfeito.',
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
            'max_output_tokens' => 180,
        ];

        if (str_starts_with((string) $settings['model'], 'gpt-5')) {
            $payload['reasoning'] = [
                'effort' => 'minimal',
            ];
        }

        try {
            Log::info('OpenAI conversation summary request prepared.', [
                'conversation_id' => $conversation->id,
                'organization_id' => $conversation->organization_id,
                'base_url' => $settings['base_url'],
                'credential_source' => $settings['credential_source'] ?? null,
                'raw_request' => $payload,
            ]);

            $response = Http::baseUrl((string) $settings['base_url'])
                ->withToken((string) $settings['api_key'])
                ->acceptJson()
                ->timeout((int) config('services.openai.timeout', 20))
                ->post('responses', $payload);

            if ($response->failed()) {
                Log::warning('OpenAI conversation summary request failed.', [
                    'conversation_id' => $conversation->id,
                    'status' => $response->status(),
                    'body' => $response->json(),
                    'model' => $payload['model'],
                    'raw_request' => $payload,
                    'raw_response' => $response->json() ?? $response->body(),
                ]);

                return null;
            }

            $json = $response->json();
            $summary = $this->extractSummaryText(is_array($json) ? $json : []);

            Log::info('OpenAI conversation summary succeeded.', [
                'conversation_id' => $conversation->id,
                'organization_id' => $conversation->organization_id,
                'model' => $json['model'] ?? $payload['model'],
                'usage' => $json['usage'] ?? null,
                'response_id' => $json['id'] ?? null,
                'summary_preview' => mb_substr($summary, 0, 180),
                'raw_request' => $payload,
                'raw_response' => $json,
            ]);

            return [
                'summary' => $summary,
                'usage' => is_array($json['usage'] ?? null) ? $json['usage'] : [],
                'model' => (string) ($json['model'] ?? $payload['model']),
                'response_id' => $json['id'] ?? null,
            ];
        } catch (Throwable $exception) {
            Log::warning('OpenAI conversation summary request threw an exception.', [
                'conversation_id' => $conversation->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param Collection<int, ConversationMessage> $messages
     */
    private function buildConversationPrompt(Conversation $conversation, Collection $messages): string
    {
        $lines = [
            'Atendimento atual ID: ' . $conversation->id,
            'Responsavel / aluno(a): ' . ($conversation->contact?->name ?: 'Nao identificado'),
            'Telefone: ' . ($conversation->contact?->phone ?: '-'),
            'Setor atual: ' . ($conversation->currentDepartment?->name ?: '-'),
            'Status atual: ' . Conversation::statusLabel($conversation->status),
            'Assunto: ' . ($conversation->subject ?: '-'),
            'Total de mensagens consideradas: ' . $messages->count(),
            'Ultimas 3 mensagens do cliente/solicitante:',
        ];

        $recentCustomerMessages = $messages
            ->filter(fn (ConversationMessage $message) => in_array($message->sender_type, ['contact', 'requester'], true))
            ->take(-3)
            ->values();

        if ($recentCustomerMessages->isEmpty()) {
            $lines[] = '- Nenhuma mensagem recente do cliente/solicitante.';
        } else {
            foreach ($recentCustomerMessages as $message) {
                $lines[] = '- ' . $this->messageActorLabel($message) . ': ' . $this->messageContentLabel($message);
            }
        }

        $lines[] = 'Transcricao do atendimento atual:';

        foreach ($messages as $message) {
            $lines[] = '- ' . $this->messageActorLabel($message) . ': ' . $this->messageContentLabel($message);
        }

        return implode("\n", $lines);
    }

    private function extractSummaryText(array $payload): string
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
     * @return array{summary: string, sentiment: ?string}
     */
    private function parseStructuredSummary(string $text): array
    {
        $normalized = trim(str_replace("\r", '', $text));

        if ($normalized === '') {
            return [
                'summary' => '',
                'sentiment' => null,
            ];
        }

        $summary = '';
        $sentiment = null;

        foreach (preg_split("/\n+/", $normalized) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (preg_match('/^resumo\s*:\s*(.+)$/iu', $line, $matches) === 1) {
                $summary = trim($matches[1]);
                continue;
            }

            if (preg_match('/^humor\s*:\s*(.+)$/iu', $line, $matches) === 1) {
                $sentiment = $this->normalizeSentimentLabel($matches[1]);
            }
        }

        if ($summary === '') {
            $summary = $normalized;
        }

        return [
            'summary' => $summary,
            'sentiment' => $sentiment,
        ];
    }

    private function normalizeSentimentLabel(string $sentiment): ?string
    {
        $normalized = trim((string) preg_replace('/\s+/', ' ', mb_strtolower($sentiment)));

        if ($normalized === '') {
            return null;
        }

        return match ($normalized) {
            'preocupada', 'preocupado' => 'preocupado',
            'frustrada', 'frustrado' => 'frustrado',
            'irritada', 'irritado', 'indignada', 'indignado' => 'irritado',
            'confusa', 'confuso' => 'confuso',
            'calma', 'calmo', 'tranquila', 'tranquilo' => 'calmo',
            'ansiosa', 'ansioso', 'apreensiva', 'apreensivo' => 'ansioso',
            'satisfeita', 'satisfeito' => 'satisfeito',
            default => $normalized,
        };
    }

    private function messageActorLabel(ConversationMessage $message): string
    {
        return match ($message->sender_type) {
            'contact' => 'Responsavel',
            'attendant' => $message->senderUser?->name ? 'Atendente ' . $message->senderUser->name : 'Atendente',
            'requester' => $message->senderUser?->name ? 'Solicitante ' . $message->senderUser->name : 'Solicitante',
            default => $message->senderUser?->name ?: 'Sistema',
        };
    }

    private function messageContentLabel(ConversationMessage $message): string
    {
        $body = trim((string) $message->body);
        $message->loadMissing('attachments');
        $attachmentLabels = $message->attachments
            ->map(fn ($attachment) => $attachment->display_name ?: $attachment->original_name ?: ('Anexo #' . $attachment->id))
            ->filter()
            ->values();

        if ($attachmentLabels->isNotEmpty()) {
            $attachmentText = 'Anexo(s): ' . $attachmentLabels->implode(', ');

            return $body !== ''
                ? $body . ' [' . $attachmentText . ']'
                : '[' . $attachmentText . ']';
        }

        return $body;
    }

    private function estimateCostUsd(string $model, int $inputTokens, int $outputTokens): float
    {
        $pricing = self::MODEL_PRICING_PER_MILLION[$model] ?? null;

        if ($pricing === null) {
            return 0.0;
        }

        $inputCost = ($inputTokens / 1_000_000) * $pricing['input'];
        $outputCost = ($outputTokens / 1_000_000) * $pricing['output'];

        return round($inputCost + $outputCost, 6);
    }
}
