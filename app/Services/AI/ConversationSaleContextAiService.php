<?php

namespace App\Services\AI;

use App\Jobs\ProcessConversationSaleAnalysis;
use App\Models\ApiUsageLog;
use App\Models\Conversation;
use App\Models\ConversationAttachmentOcrResult;
use App\Models\ConversationMessage;
use App\Services\Conversations\ConversationSaleItemExtractor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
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

    private const ATTENDANT_CONFIRMATION_PATTERNS = [
        '/\b(?:pagamento\s+confirmado|compra\s+confirmada|compra\s+efetuada|reserva\s+confirmada)\b/iu',
        '/\b(?:sua\s+mesa\s+e|mesa\s+numero|mesa\s+n[úu]mero)\b/iu',
        '/\b(?:obrigad[oa]\s+pela\s+aquisi[cç][aã]o|retirar\s+as\s+pulseiras|retirada\s+das\s+pulseir)/iu',
        '/\b(?:pode\s+por\s+no\s+nome|pode\s+colocar\s+no\s+nome)\b/iu',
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

    public function __construct(
        private readonly ConversationSaleItemExtractor $saleItemExtractor,
    ) {}

    public function isConfigured(): bool
    {
        return (bool) config('services.openai.sales_analysis_enabled', true)
            && filled(config('services.openai.api_key'));
    }

    /**
     * @return array{
     *   items: array<string, int>,
     *   summary: string,
     *   evidence: array<int, string>,
     *   purchases: array<int, array{label:string,items:array<string,int>,summary:string,evidence:array<int,string>,status:string}>,
     *   source: string
     * }|null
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

    public function hasFreshCachedSummaryGeneratedAfter(Conversation $conversation, CarbonInterface $generatedAfter): bool
    {
        $metadata = $conversation->metadata ?? [];
        $analysis = $metadata['sale_ai_analysis'] ?? null;

        if (! is_array($analysis) || ! $this->isCacheFresh($conversation, $analysis)) {
            return false;
        }

        $generatedAt = $analysis['generated_at'] ?? null;

        if (! is_string($generatedAt) || trim($generatedAt) === '') {
            return false;
        }

        try {
            return Carbon::parse($generatedAt)->greaterThanOrEqualTo($generatedAfter);
        } catch (Throwable) {
            return false;
        }
    }

    public function refreshIfStale(Conversation $conversation): void
    {
        if (! $conversation->organization?->hasFeature('ai')) {
            return;
        }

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

        ProcessConversationSaleAnalysis::dispatch($conversation->id)->afterResponse();
    }

    /**
     * @return array{
     *   items: array<string, int>,
     *   summary: string,
     *   evidence: array<int, string>,
     *   purchases: array<int, array{label:string,items:array<string,int>,summary:string,evidence:array<int,string>,status:string}>,
     *   source: string
     * }|null
     */
    public function analyzeAndStore(Conversation $conversation, bool $force = false): ?array
    {
        if (! $conversation->organization?->hasFeature('ai')) {
            return null;
        }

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
            $normalized = $this->reconcileWithRuleSummary($conversation, $normalized);
            $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
            $model = (string) ($json['model'] ?? $this->model());

            $metadata['sale_ai_analysis'] = [
                'items' => $normalized['items'],
                'summary' => $normalized['summary'],
                'evidence' => $normalized['evidence'],
                'purchases' => $normalized['purchases'],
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
                                'Leia o atendimento inteiro enviado no prompt e reconstrua todas as compras feitas ao longo da conversa.',
                                'Considere pedidos, ajustes, complementos, retornos do cliente dias depois, numero de mesa como referencia e comprovantes OCR quando aparecerem.',
                                'Nao some cardapios, tabelas de preco, mensagens automaticas nem informacoes institucionais como se fossem compra.',
                                'Mesa de 5 lugares significa 1 mesa e 1 cadeira adicional; mesa 65 significa numero da mesa, nao quantidade.',
                                'Para considerar uma compra como concluida, espere sinal de confirmacao do atendente, como confirmacao da reserva, numero da mesa, confirmacao de pagamento ou mensagem equivalente de fechamento.',
                                'Exemplos de confirmacao valida: "Suas mesas sao 120 e 121", "vao estar no seu nome", "sua mesa e a numero 126", "obrigado pela aquisicao".',
                                'Nao considere compra concluida apenas por intencao do cliente, envio de comprovante ou envio da chave Pix sem retorno confirmatorio do atendente.',
                                'Quando o cliente voltar depois e fizer nova compra no mesmo atendimento, some apenas as compras confirmadas ao longo de todo o historico.',
                                'Se houver mais de uma compra ou complemento no mesmo atendimento, separe em uma lista cronologica de eventos.',
                                'Responda somente com JSON valido neste formato:',
                                '{"items":{"mesa":0,"cadeira":0,"bingao":0},"summary":"","evidence":[""],"purchases":[{"label":"Compra 1","items":{"mesa":0,"cadeira":0,"bingao":0},"summary":"","evidence":[""],"status":"confirmed"}],"confidence":0.0}',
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
     * @param  Collection<int, ConversationMessage>  $messages
     */
    private function buildConversationPrompt(Conversation $conversation, Collection $messages): string
    {
        $lines = [
            'Atendimento atual ID: '.$conversation->id,
            'Cliente: '.($conversation->contact?->name ?: 'Nao identificado'),
            'Telefone: '.($conversation->contact?->phone ?: '-'),
            'Departamento: '.($conversation->currentDepartment?->name ?: '-'),
            'Sinais estruturados internos: '.$this->structuredSignalsLabel($conversation),
            'Transcricao completa relevante do atendimento:',
        ];

        foreach ($messages as $message) {
            $timestamp = $message->created_at?->format('d/m/Y H:i') ?? '-';
            $lines[] = '- ['.$timestamp.'] Mensagem #'.$message->id.' '.$this->messageActorLabel($message).': '.$this->messageContentLabel($message);
        }

        return implode("\n", $lines);
    }

    private function structuredSignalsLabel(Conversation $conversation): string
    {
        $ruleSummary = $this->saleItemExtractor->extractFromConversation($conversation);
        $parts = [];

        if (($ruleSummary['summary'] ?? '') !== '') {
            $parts[] = 'regra_local='.$ruleSummary['summary'];
        } else {
            $parts[] = 'regra_local=sem_itens';
        }

        $receiptAmount = $this->completedReceiptAmount($conversation);

        if ($receiptAmount > 0) {
            $parts[] = 'pago_ocr_total=R$ '.number_format($receiptAmount, 2, ',', '.');
        }

        $confirmationSnippets = $conversation->messages
            ->filter(fn (ConversationMessage $message) => $message->direction === 'outbound')
            ->map(fn (ConversationMessage $message) => trim((string) $message->body))
            ->filter(fn (string $body) => $body !== '' && $this->looksLikeAttendantConfirmation($body))
            ->map(fn (string $body) => preg_replace('/\s+/', ' ', $body))
            ->take(3)
            ->values()
            ->all();

        if ($confirmationSnippets !== []) {
            $parts[] = 'confirmacoes='.implode(' || ', $confirmationSnippets);
        }

        return implode(' | ', $parts);
    }

    private function messageActorLabel(ConversationMessage $message): string
    {
        return match ($message->sender_type) {
            'contact' => 'Cliente',
            'requester' => 'Cliente',
            'attendant' => $message->senderUser?->name ? 'Atendente '.$message->senderUser->name : 'Atendente',
            default => $message->senderUser?->name ?: 'Sistema',
        };
    }

    private function messageContentLabel(ConversationMessage $message): string
    {
        $body = $message->sender_type === 'attendant'
            ? $this->sanitizeAttendantMessageBody((string) $message->body)
            : trim((string) $message->body);
        $parts = [];

        if ($body !== '') {
            $parts[] = $body;
        }

        foreach ($message->attachments as $attachment) {
            $label = $attachment->display_name ?: $attachment->original_name ?: ('Anexo #'.$attachment->id);
            $ocrText = trim((string) ($attachment->ocrResult?->raw_text ?? ''));

            $parts[] = 'Anexo: '.$label;

            if ($ocrText !== '') {
                $parts[] = 'OCR do anexo: '.preg_replace('/\s+/', ' ', mb_substr($ocrText, 0, 280));
            }
        }

        return implode(' | ', array_filter($parts)) ?: '[sem texto]';
    }

    private function sanitizeAttendantMessageBody(string $body): string
    {
        $normalizedBody = trim((string) preg_replace('/\r\n?/', "\n", $body));

        if ($normalizedBody === '') {
            return '';
        }

        $lines = collect(preg_split('/\n+/', $normalizedBody) ?: [])
            ->map(fn (string $line) => trim($line))
            ->filter(fn (string $line) => $line !== '')
            ->values();

        if ($lines->isEmpty()) {
            return '';
        }

        $productLines = $lines
            ->filter(fn (string $line) => preg_match('/\b(?:mesa|mesas|cadeira|cadeiras|bing[aã]o|bingo|cartela)\b/iu', $line) === 1)
            ->values();

        $pixLines = $lines
            ->filter(fn (string $line) => $this->looksLikePixReference($line))
            ->values();

        $confirmationLines = $lines
            ->filter(fn (string $line) => $this->looksLikeAttendantConfirmation($line))
            ->values();

        $selected = collect()
            ->merge($productLines)
            ->merge($pixLines)
            ->merge($confirmationLines)
            ->map(fn (string $line) => trim((string) preg_replace('/\s+/', ' ', $line)))
            ->filter()
            ->unique()
            ->values();

        if ($selected->isEmpty()) {
            return trim((string) preg_replace('/\s+/', ' ', $normalizedBody));
        }

        return $selected->implode(' | ');
    }

    private function looksLikePixReference(string $line): bool
    {
        return preg_match('/\b(?:pix|chave\s+pix|cnpj)\b/iu', $line) === 1
            || preg_match('/\b\d{2}\.?\d{3}\.?\d{3}\/?\d{4}\-?\d{2}\b/u', $line) === 1;
    }

    private function looksLikeAttendantConfirmation(string $line): bool
    {
        foreach (self::ATTENDANT_CONFIRMATION_PATTERNS as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        foreach ([
            '/\b(?:(?:sua|suas)\s+mesa(?:s)?\s+(?:e|eh|sao|s[aã]o)|mesa(?:s)?\s+(?:numero|n[Ãºu]mero)s?)\b/iu',
            '/\b(?:vai\s+estar\s+no\s+seu\s+nome|v[aã]o\s+estar\s+no\s+seu\s+nome)\b/iu',
        ] as $pattern) {
            if (preg_match($pattern, $line) === 1) {
                return true;
            }
        }

        return false;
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
            'purchases' => [],
            'confidence' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *   items: array<string, int>,
     *   summary: string,
     *   evidence: array<int, string>,
     *   purchases: array<int, array{label:string,items:array<string,int>,summary:string,evidence:array<int,string>,status:string}>,
     *   source: string
     * }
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

        $items = $this->applyItemSanityHeuristics(
            $items,
            $rawItems,
            $summary,
            collect($payload['evidence'] ?? [])
                ->filter(fn ($line) => is_string($line))
                ->map(fn ($line) => (string) $line)
                ->all()
        );

        if ($summary === '' && $items !== []) {
            $summary = $this->buildItemsSummary($items);
        }

        $rawPurchases = is_array($payload['purchases'] ?? null) ? $payload['purchases'] : [];
        $purchases = [];

        foreach (array_values($rawPurchases) as $index => $purchase) {
            if (! is_array($purchase)) {
                continue;
            }

            $purchaseItems = $this->normalizeItemsArray(is_array($purchase['items'] ?? null) ? $purchase['items'] : []);

            if ($purchaseItems === []) {
                continue;
            }

            $purchaseEvidence = collect($purchase['evidence'] ?? [])
                ->filter(fn ($line) => is_string($line) && trim($line) !== '')
                ->map(fn ($line) => trim((string) preg_replace('/\s+/', ' ', $line)))
                ->take(3)
                ->values()
                ->all();

            $purchaseSummary = trim((string) ($purchase['summary'] ?? ''));

            $purchaseItems = $this->applyItemSanityHeuristics(
                $purchaseItems,
                is_array($purchase['items'] ?? null) ? $purchase['items'] : [],
                $purchaseSummary,
                $purchaseEvidence
            );

            if ($purchaseSummary === '') {
                $purchaseSummary = $this->buildItemsSummary($purchaseItems);
            }

            $purchases[] = [
                'label' => trim((string) ($purchase['label'] ?? '')) ?: 'Compra '.($index + 1),
                'items' => $purchaseItems,
                'summary' => $purchaseSummary,
                'evidence' => $purchaseEvidence,
                'status' => trim((string) ($purchase['status'] ?? 'confirmed')) ?: 'confirmed',
            ];
        }

        if ($purchases === [] && $items !== []) {
            $purchases[] = [
                'label' => 'Compra 1',
                'items' => $items,
                'summary' => $summary,
                'evidence' => $evidence,
                'status' => 'confirmed',
            ];
        }

        return [
            'items' => $items,
            'summary' => $summary,
            'evidence' => $evidence,
            'purchases' => $purchases,
            'source' => $source,
        ];
    }

    /**
     * @param  array<string,mixed>  $rawItems
     * @return array<string,int>
     */
    private function normalizeItemsArray(array $rawItems): array
    {
        $items = [];

        foreach (['mesa', 'cadeira', 'bingao'] as $key) {
            $quantity = is_numeric($rawItems[$key] ?? null) ? (int) $rawItems[$key] : 0;
            $quantity = max(0, min($quantity, self::MAX_ITEMS[$key]));

            if ($quantity > 0) {
                $items[$key] = $quantity;
            }
        }

        return $items;
    }

    /**
     * @param  array<string,int>  $items
     */
    private function buildItemsSummary(array $items): string
    {
        $labels = [
            'mesa' => ['Mesa', 'Mesas'],
            'cadeira' => ['Cadeira', 'Cadeiras'],
            'bingao' => ['Bingao', 'Bingoes/cartelas'],
        ];

        $parts = [];

        foreach ($items as $key => $quantity) {
            $parts[] = $quantity.' '.($labels[$key][$quantity === 1 ? 0 : 1] ?? $key);
        }

        return implode(', ', $parts);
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

    /**
     * @param  array<string,int>  $items
     * @param  array<string,mixed>  $rawItems
     * @param  array<int,string>  $evidence
     * @return array<string,int>
     */
    private function applyItemSanityHeuristics(array $items, array $rawItems, string $summary, array $evidence): array
    {
        $corpus = mb_strtolower(trim(implode(' | ', array_filter([
            $summary,
            ...$evidence,
        ]))));

        if ($corpus === '') {
            return $items;
        }

        $rawMesa = is_numeric($rawItems['mesa'] ?? null) ? (int) $rawItems['mesa'] : null;

        if (($items['mesa'] ?? 0) > 1) {
            $mentionsSingleTable = preg_match('/\b(?:uma|1)\s+mesa\b/u', $corpus) === 1;
            $looksLikeTableReference = preg_match('/\bmesa\s+(?:numero\s+|n(?:u|ú)mero\s+|para\s+)?\d{2,3}\b/u', $corpus) === 1;

            if ($mentionsSingleTable && $looksLikeTableReference) {
                $items['mesa'] = 1;
            } elseif (($rawMesa ?? 0) > self::MAX_ITEMS['mesa'] && $looksLikeTableReference) {
                $items['mesa'] = 1;
            }
        }

        if (($items['cadeira'] ?? 0) > 0 && preg_match('/\bsem\s+cadeiras?\b/u', $corpus) === 1) {
            unset($items['cadeira']);
        }

        return array_filter($items, fn (int $quantity) => $quantity > 0);
    }

    /**
     * @param array{
     *   items: array<string,int>,
     *   summary: string,
     *   evidence: array<int,string>,
     *   purchases: array<int, array{label:string,items:array<string,int>,summary:string,evidence:array<int,string>,status:string}>,
     *   source: string
     * } $normalized
     * @return array{
     *   items: array<string,int>,
     *   summary: string,
     *   evidence: array<int,string>,
     *   purchases: array<int, array{label:string,items:array<string,int>,summary:string,evidence:array<int,string>,status:string}>,
     *   source: string
     * }
     */
    private function reconcileWithRuleSummary(Conversation $conversation, array $normalized): array
    {
        $ruleSummary = $this->saleItemExtractor->extractFromConversation($conversation);

        if (($ruleSummary['items'] ?? []) === []) {
            return $normalized;
        }

        $paidAmount = $this->completedReceiptAmount($conversation);
        $ruleExpectedAmount = $this->expectedAmount($ruleSummary['items']);
        $aiExpectedAmount = $this->expectedAmount($normalized['items'] ?? []);
        $ruleMatchesPayment = $paidAmount > 0 && abs($paidAmount - $ruleExpectedAmount) <= 0.01;
        $aiHasNoItems = ($normalized['items'] ?? []) === [];
        $aiClearlyMissedConfirmedSale = $aiHasNoItems || ($ruleMatchesPayment && abs($paidAmount - $aiExpectedAmount) > 0.01);

        if (! $aiClearlyMissedConfirmedSale) {
            return $normalized;
        }

        return [
            'items' => $ruleSummary['items'],
            'summary' => $ruleSummary['summary'],
            'evidence' => $ruleSummary['evidence'],
            'purchases' => $ruleSummary['items'] !== []
                ? [[
                    'label' => 'Compra 1',
                    'items' => $ruleSummary['items'],
                    'summary' => $ruleSummary['summary'],
                    'evidence' => $ruleSummary['evidence'],
                    'status' => 'confirmed',
                ]]
                : [],
            'source' => 'ai',
        ];
    }

    private function completedReceiptAmount(Conversation $conversation): float
    {
        $amount = 0.0;
        $seen = [];

        foreach ($conversation->attachments as $attachment) {
            $ocrResult = $attachment->ocrResult;

            if ($ocrResult?->status !== ConversationAttachmentOcrResult::STATUS_COMPLETED) {
                continue;
            }

            $data = $ocrResult->extracted_data ?? [];

            if (($data['is_payment_receipt'] ?? false) !== true) {
                continue;
            }

            $parsedAmount = $this->parseAmount((string) ($data['amount'] ?? ''));

            if ($parsedAmount === null) {
                $parsedAmount = $this->parseAmount((string) $ocrResult->raw_text);
            }

            if ($parsedAmount !== null) {
                $transactionId = trim((string) ($data['transaction_id'] ?? ''));
                $dedupeKey = $transactionId !== ''
                    ? 'tx:'.mb_strtolower($transactionId)
                    : 'msg:'.(int) $ocrResult->conversation_message_id.'|amount:'.number_format($parsedAmount, 2, '.', '');

                if (isset($seen[$dedupeKey])) {
                    continue;
                }

                $seen[$dedupeKey] = true;
                $amount += $parsedAmount;
            }
        }

        return round($amount, 2);
    }

    /**
     * @param  array<string,int>  $items
     */
    private function expectedAmount(array $items): float
    {
        $prices = [
            'mesa' => 60.0,
            'cadeira' => 20.0,
            'bingao' => 20.0,
        ];

        $total = 0.0;

        foreach ($items as $key => $quantity) {
            $total += ($prices[$key] ?? 0.0) * $quantity;
        }

        return round($total, 2);
    }

    private function parseAmount(string $text): ?float
    {
        if (preg_match('/(?:r\$\s*)?(\d{1,5}(?:\.\d{3})*(?:[,.]\d{2})|\d{1,5},\d{2}|\d{1,5}\.\d{2})/iu', $text, $matches) !== 1) {
            return null;
        }

        $normalized = str_replace('.', '', $matches[1]);
        $normalized = str_replace(',', '.', $normalized);

        return is_numeric($normalized) ? round((float) $normalized, 2) : null;
    }
}
