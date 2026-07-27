<?php

namespace App\Services\AI;

use App\Models\ApiUsageLog;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ConversationAudioTranscriptionService
{
    /**
     * @var array<string, array{input: float, output: float}>
     */
    private const MODEL_PRICING_PER_MILLION = [
        'gpt-4o-mini-transcribe' => ['input' => 1.25, 'output' => 5.00],
        'gpt-4o-mini-transcribe-2025-12-15' => ['input' => 1.25, 'output' => 5.00],
        'gpt-4o-transcribe' => ['input' => 2.50, 'output' => 10.00],
    ];

    public function isConfigured(): bool
    {
        return (bool) config('services.openai.transcription_enabled', false)
            && filled(config('services.openai.api_key'));
    }

    public function isEligible(ConversationAttachment $attachment): bool
    {
        if ($attachment->media_type !== 'audio') {
            return false;
        }

        $mimeType = strtolower((string) $attachment->mime_type);
        $supportedMimeTypes = [
            'audio/flac',
            'audio/mpeg',
            'audio/mp4',
            'audio/mpga',
            'audio/m4a',
            'audio/x-m4a',
            'audio/ogg',
            'audio/wav',
            'audio/x-wav',
            'audio/webm',
        ];

        if (! collect($supportedMimeTypes)->contains(
            fn (string $supported) => $mimeType === $supported || str_starts_with($mimeType, $supported.';')
        )) {
            return false;
        }

        $maxBytes = (int) config('services.openai.transcription_max_file_size', 20 * 1024 * 1024);

        return (int) $attachment->file_size <= $maxBytes;
    }

    public function process(
        ConversationAttachment $attachment,
        bool $force = false,
    ): ConversationAttachmentTranscription {
        $result = ConversationAttachmentTranscription::query()->firstOrCreate(
            ['conversation_attachment_id' => $attachment->id],
            [
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'conversation_message_id' => $attachment->conversation_message_id,
                'provider' => 'openai',
                'status' => ConversationAttachmentTranscription::STATUS_PENDING,
            ]
        );

        if (! $force && ! $result->wasRecentlyCreated) {
            return $result;
        }

        if (! $this->isConfigured()) {
            return $this->markSkipped($result, 'Transcricao OpenAI desativada ou sem OPENAI_API_KEY.');
        }

        if (! $this->isEligible($attachment)) {
            return $this->markSkipped($result, 'Tipo ou tamanho de audio nao elegivel para transcricao.');
        }

        $disk = Storage::disk($attachment->storage_disk);

        if (! $disk->exists($attachment->storage_path)) {
            return $this->markFailed($result, 'Arquivo de audio nao encontrado no storage.');
        }

        $model = $this->model();
        $result->forceFill([
            'status' => ConversationAttachmentTranscription::STATUS_PROCESSING,
            'model' => $model,
            'error_message' => null,
        ])->save();

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.openai.api_key'))
                ->acceptJson()
                ->timeout((int) config('services.openai.transcription_timeout', 120))
                ->attach(
                    'file',
                    $disk->get($attachment->storage_path),
                    $attachment->display_name ?: 'audio.ogg',
                    ['Content-Type' => $attachment->mime_type ?: 'audio/ogg']
                )
                ->post('audio/transcriptions', [
                    'model' => $model,
                    'language' => (string) config('services.openai.transcription_language', 'pt'),
                    'response_format' => 'json',
                    'prompt' => (string) config(
                        'services.openai.transcription_prompt',
                        'Atendimento escolar em portugues do Brasil. Podem aparecer nomes de alunos, responsaveis, turmas, matriculas, departamentos e pagamentos.'
                    ),
                ]);

            if ($response->failed()) {
                Log::warning('OpenAI audio transcription failed response.', [
                    'attachment_id' => $attachment->id,
                    'conversation_id' => $attachment->conversation_id,
                    'status' => $response->status(),
                ]);

                return $this->markFailed($result, 'A OpenAI retornou erro ao transcrever o audio.');
            }

            $json = $response->json();
            $json = is_array($json) ? $json : [];
            $transcript = trim((string) ($json['text'] ?? ''));

            if ($transcript === '') {
                return $this->markFailed($result, 'A OpenAI nao retornou texto para o audio.');
            }

            $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
            $inputTokens = (int) ($usage['input_tokens'] ?? 0);
            $outputTokens = (int) ($usage['output_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($inputTokens + $outputTokens));
            $resolvedModel = (string) ($json['model'] ?? $model);
            $estimatedCost = $this->estimateCostUsd($resolvedModel, $inputTokens, $outputTokens);

            $result->forceFill([
                'status' => ConversationAttachmentTranscription::STATUS_COMPLETED,
                'model' => $resolvedModel,
                'transcript' => $transcript,
                'searchable_text' => $this->normalizeSearchText($transcript),
                'language' => (string) ($json['language'] ?? config('services.openai.transcription_language', 'pt')),
                'segments' => is_array($json['segments'] ?? null) ? $json['segments'] : null,
                'duration_seconds' => is_numeric($json['duration'] ?? null) ? (float) $json['duration'] : null,
                'error_message' => null,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $estimatedCost,
                'processed_at' => now(),
            ])->save();

            ApiUsageLog::query()->create([
                'organization_id' => $attachment->organization_id,
                'conversation_id' => $attachment->conversation_id,
                'user_id' => null,
                'provider' => 'openai',
                'feature' => 'audio_transcription',
                'model' => $resolvedModel,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $estimatedCost,
                'currency' => 'USD',
                'metadata' => [
                    'attachment_id' => $attachment->id,
                    'message_id' => $attachment->conversation_message_id,
                    'mime_type' => $attachment->mime_type,
                    'duration_seconds' => $result->duration_seconds,
                    'status' => 'completed',
                ],
            ]);

            return $result->refresh();
        } catch (Throwable $exception) {
            Log::warning('OpenAI audio transcription threw exception.', [
                'attachment_id' => $attachment->id,
                'conversation_id' => $attachment->conversation_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return $this->markFailed($result, 'Falha inesperada ao transcrever o audio.');
        }
    }

    private function normalizeSearchText(string $text): string
    {
        return Str::of($text)
            ->ascii()
            ->lower()
            ->replaceMatches('/\s+/', ' ')
            ->trim()
            ->toString();
    }

    private function markSkipped(
        ConversationAttachmentTranscription $result,
        string $message,
    ): ConversationAttachmentTranscription {
        $result->forceFill([
            'status' => ConversationAttachmentTranscription::STATUS_SKIPPED,
            'error_message' => $message,
            'processed_at' => now(),
        ])->save();

        return $result->refresh();
    }

    private function markFailed(
        ConversationAttachmentTranscription $result,
        string $message,
    ): ConversationAttachmentTranscription {
        $result->forceFill([
            'status' => ConversationAttachmentTranscription::STATUS_FAILED,
            'error_message' => $message,
            'processed_at' => now(),
        ])->save();

        return $result->refresh();
    }

    private function model(): string
    {
        return (string) config('services.openai.transcription_model', 'gpt-4o-mini-transcribe');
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
