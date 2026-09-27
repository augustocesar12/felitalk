<?php

namespace App\Services\AI;

use App\Models\ApiUsageLog;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentOcrResult;
use App\Services\Storage\AttachmentStorageService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ConversationAttachmentOcrService
{
    public function __construct(private readonly AttachmentStorageService $storageService) {}

    /**
     * @var array<string, array{input: float, output: float}>
     */
    private const MODEL_PRICING_PER_MILLION = [
        'gpt-5.5' => ['input' => 5.00, 'output' => 30.00],
        'gpt-5.4' => ['input' => 2.50, 'output' => 15.00],
        'gpt-5.4-mini' => ['input' => 0.75, 'output' => 4.50],
        'gpt-5.4-nano' => ['input' => 0.20, 'output' => 1.50],
        'gpt-5' => ['input' => 1.25, 'output' => 10.00],
        'gpt-5-mini' => ['input' => 0.25, 'output' => 2.00],
        'gpt-5-nano' => ['input' => 0.05, 'output' => 0.40],
        'gpt-4.1' => ['input' => 2.00, 'output' => 8.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
        'gpt-4.1-nano' => ['input' => 0.10, 'output' => 0.40],
        'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
    ];

    public function isConfigured(): bool
    {
        return (bool) config('services.openai.ocr_enabled', false)
            && filled(config('services.openai.api_key'));
    }

    public function isEligible(ConversationAttachment $attachment): bool
    {
        if (! in_array($attachment->media_type, ['image', 'document'], true)) {
            return false;
        }

        if (
            $attachment->media_type === 'document'
            && ! str_starts_with(strtolower((string) $attachment->mime_type), 'application/pdf')
        ) {
            return false;
        }

        $maxBytes = (int) config('services.openai.ocr_max_file_size', 15 * 1024 * 1024);

        return (int) $attachment->file_size <= $maxBytes;
    }

    public function process(ConversationAttachment $attachment, bool $force = false): ConversationAttachmentOcrResult
    {
        $attachment->loadMissing(['conversation', 'message']);

        $result = ConversationAttachmentOcrResult::query()->firstOrCreate(
            ['conversation_attachment_id' => $attachment->id],
            [
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'conversation_message_id' => $attachment->conversation_message_id,
                'provider' => 'openai',
                'status' => ConversationAttachmentOcrResult::STATUS_PENDING,
            ]
        );

        if (! $force && ! $result->wasRecentlyCreated) {
            return $result;
        }

        if (! $attachment->organization?->hasFeature('document_ocr')) {
            return $this->markSkipped($result, 'OCR indisponivel na licenca.');
        }

        if (! $this->isConfigured()) {
            return $this->markSkipped($result, 'OCR OpenAI desativado ou sem OPENAI_API_KEY.');
        }

        if (! $this->isEligible($attachment)) {
            return $this->markSkipped($result, 'Tipo ou tamanho de anexo nao elegivel para OCR.');
        }

        if (! $this->storageService->exists($attachment)) {
            return $this->markFailed($result, 'Arquivo do anexo nao encontrado no storage.');
        }

        $binary = $this->storageService->get($attachment);

        $result->forceFill([
            'status' => ConversationAttachmentOcrResult::STATUS_PROCESSING,
            'model' => $this->model(),
            'error_message' => null,
        ])->save();

        try {
            $payload = $this->buildPayload($attachment, $binary);
            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.openai.api_key'))
                ->acceptJson()
                ->timeout((int) config('services.openai.timeout', 20))
                ->post('responses', $payload);

            if ($response->failed()) {
                Log::warning('OpenAI attachment OCR failed response.', [
                    'attachment_id' => $attachment->id,
                    'conversation_id' => $attachment->conversation_id,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);

                return $this->markFailed($result, 'A OpenAI retornou erro ao processar o OCR.');
            }

            $json = $response->json();
            $outputText = $this->extractOutputText(is_array($json) ? $json : []);
            $extracted = $this->parseJsonOutput($outputText);
            $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
            $model = (string) ($json['model'] ?? $this->model());
            $inputTokens = (int) ($usage['input_tokens'] ?? 0);
            $outputTokens = (int) ($usage['output_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($inputTokens + $outputTokens));
            $rawText = trim((string) ($extracted['raw_text'] ?? $outputText));
            $searchableText = $this->buildSearchableText($rawText, $extracted);

            $result->forceFill([
                'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
                'model' => $model,
                'raw_text' => $rawText,
                'searchable_text' => $searchableText,
                'extracted_data' => $extracted,
                'error_message' => null,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $this->estimateCostUsd($model, $inputTokens, $outputTokens),
                'processed_at' => now(),
            ])->save();

            ApiUsageLog::query()->create([
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'user_id' => null,
                'provider' => 'openai',
                'feature' => 'attachment_ocr',
                'model' => $model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $result->estimated_cost_usd,
                'currency' => 'USD',
                'metadata' => [
                    'attachment_id' => $attachment->id,
                    'message_id' => $attachment->conversation_message_id,
                    'mime_type' => $attachment->mime_type,
                    'media_type' => $attachment->media_type,
                    'response_id' => $json['id'] ?? null,
                    'status' => 'completed',
                ],
            ]);

            return $result->refresh();
        } catch (Throwable $exception) {
            Log::warning('OpenAI attachment OCR threw exception.', [
                'attachment_id' => $attachment->id,
                'conversation_id' => $attachment->conversation_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return $this->markFailed($result, 'Falha inesperada ao processar OCR do anexo.');
        }
    }

    private function buildPayload(ConversationAttachment $attachment, string $binary): array
    {
        $content = [
            [
                'type' => 'input_text',
                'text' => $this->prompt(),
            ],
        ];

        if ($attachment->media_type === 'image') {
            $content[] = [
                'type' => 'input_image',
                'image_url' => sprintf(
                    'data:%s;base64,%s',
                    $attachment->mime_type ?: 'image/jpeg',
                    base64_encode($binary)
                ),
            ];
        } else {
            $content[] = [
                'type' => 'input_file',
                'filename' => $attachment->display_name ?: 'comprovante.pdf',
                'file_data' => sprintf(
                    'data:%s;base64,%s',
                    $attachment->mime_type ?: 'application/pdf',
                    base64_encode($binary)
                ),
            ];
        }

        $payload = [
            'model' => $this->model(),
            'input' => [
                [
                    'role' => 'user',
                    'content' => $content,
                ],
            ],
            'max_output_tokens' => 900,
        ];

        if (str_starts_with($this->model(), 'gpt-5')) {
            $payload['reasoning'] = [
                'effort' => 'minimal',
            ];
        }

        return $payload;
    }

    private function prompt(): string
    {
        return implode("\n", [
            'Extraia texto e dados deste anexo de atendimento escolar.',
            'Se parecer comprovante de pagamento, especialmente Pix, identifique valor, data, pagador, recebedor, chave Pix e identificador da transacao quando existirem.',
            'Nao invente informacoes. Quando um campo nao existir, use null.',
            'Responda somente com JSON valido neste formato:',
            '{"raw_text":"texto extraido","is_payment_receipt":false,"payment_method":null,"amount":null,"paid_at":null,"payer_name":null,"recipient_name":null,"pix_key":null,"transaction_id":null,"confidence":0.0}',
        ]);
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
            return $this->normalizeExtractedData($decoded);
        }

        if (preg_match('/\{.*\}/s', $trimmed, $matches) === 1) {
            $decoded = json_decode($matches[0], true);

            if (is_array($decoded)) {
                return $this->normalizeExtractedData($decoded);
            }
        }

        return $this->normalizeExtractedData([
            'raw_text' => $output,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeExtractedData(array $data): array
    {
        return [
            'raw_text' => trim((string) ($data['raw_text'] ?? '')),
            'is_payment_receipt' => (bool) ($data['is_payment_receipt'] ?? false),
            'payment_method' => $this->nullableString($data['payment_method'] ?? null),
            'amount' => $this->nullableString($data['amount'] ?? null),
            'paid_at' => $this->nullableString($data['paid_at'] ?? null),
            'payer_name' => $this->nullableString($data['payer_name'] ?? null),
            'recipient_name' => $this->nullableString($data['recipient_name'] ?? null),
            'pix_key' => $this->nullableString($data['pix_key'] ?? null),
            'transaction_id' => $this->nullableString($data['transaction_id'] ?? null),
            'confidence' => is_numeric($data['confidence'] ?? null) ? (float) $data['confidence'] : null,
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        $string = trim((string) $value);

        return $string !== '' ? $string : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function buildSearchableText(string $rawText, array $data): string
    {
        $parts = [$rawText];

        foreach (Arr::flatten($data) as $value) {
            if (is_bool($value)) {
                $parts[] = $value ? 'sim true verdadeiro' : 'nao false falso';

                continue;
            }

            if ($value !== null) {
                $parts[] = (string) $value;
            }
        }

        if (($data['is_payment_receipt'] ?? false) === true) {
            $parts[] = 'comprovante pagamento venda recebido';
        }

        if (Str::lower((string) ($data['payment_method'] ?? '')) === 'pix' || filled($data['pix_key'] ?? null)) {
            $parts[] = 'pix chave pix chave-pix';
        }

        return Str::of(implode(' ', array_filter($parts)))
            ->ascii()
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->toString();
    }

    private function markSkipped(ConversationAttachmentOcrResult $result, string $message): ConversationAttachmentOcrResult
    {
        $result->forceFill([
            'status' => ConversationAttachmentOcrResult::STATUS_SKIPPED,
            'error_message' => $message,
            'processed_at' => now(),
        ])->save();

        return $result->refresh();
    }

    private function markFailed(ConversationAttachmentOcrResult $result, string $message): ConversationAttachmentOcrResult
    {
        $result->forceFill([
            'status' => ConversationAttachmentOcrResult::STATUS_FAILED,
            'error_message' => $message,
            'processed_at' => now(),
        ])->save();

        return $result->refresh();
    }

    private function model(): string
    {
        return (string) config('services.openai.ocr_model', config('services.openai.model', 'gpt-4.1-mini'));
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
