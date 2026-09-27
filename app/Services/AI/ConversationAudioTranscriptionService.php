<?php

namespace App\Services\AI;

use App\Models\ApiUsageLog;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Services\Storage\AttachmentStorageService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ConversationAudioTranscriptionService
{
    public function __construct(private readonly AttachmentStorageService $storageService) {}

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
        Log::channel('transcriptions')->info('Audio transcription processing requested.', [
            'attachment_id' => $attachment->id,
            'conversation_id' => $attachment->conversation_id,
            'organization_id' => $attachment->organization_id,
            'mime_type' => $attachment->mime_type,
            'file_size' => $attachment->file_size,
            'force' => $force,
        ]);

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
            Log::channel('transcriptions')->info('Audio transcription processing ignored: result already exists.', [
                'attachment_id' => $attachment->id,
                'transcription_id' => $result->id,
                'status' => $result->status,
            ]);

            return $result;
        }

        // Jobs can outlive a license snapshot; check again before any provider call.
        if (! $attachment->organization?->hasFeature('audio_transcription')) {
            return $this->markSkipped($result, 'Transcricao de audio indisponivel na licenca.');
        }

        if (! $this->isConfigured()) {
            return $this->markSkipped($result, 'Transcricao OpenAI desativada ou sem OPENAI_API_KEY.');
        }

        if (! $this->isEligible($attachment)) {
            return $this->markSkipped($result, 'Tipo ou tamanho de audio nao elegivel para transcricao.');
        }

        if (! $this->storageService->exists($attachment)) {
            return $this->markFailed($result, 'Arquivo de audio nao encontrado no storage.');
        }

        $model = $this->model();
        $result->forceFill([
            'status' => ConversationAttachmentTranscription::STATUS_PROCESSING,
            'model' => $model,
            'error_message' => null,
        ])->save();

        try {
            $binary = $this->storageService->get($attachment);
            $uploadMimeType = $this->normalizeUploadMimeType((string) $attachment->mime_type);
            $uploadFilename = $this->resolveUploadFilename($attachment, $uploadMimeType);
            $language = $this->transcriptionLanguage();

            Log::channel('transcriptions')->info('OpenAI audio transcription request starting.', [
                'attachment_id' => $attachment->id,
                'transcription_id' => $result->id,
                'conversation_id' => $attachment->conversation_id,
                'model' => $model,
                'mime_type' => $attachment->mime_type,
                'upload_mime_type' => $uploadMimeType,
                'upload_filename' => $uploadFilename,
                'language' => $language,
                'file_size' => $attachment->file_size,
                'actual_file_size' => strlen($binary),
                'file_signature_hex' => bin2hex(substr($binary, 0, 12)),
                'timeout_seconds' => (int) config('services.openai.transcription_timeout', 120),
            ]);

            $response = Http::baseUrl($this->baseUrl())
                ->withToken((string) config('services.openai.api_key'))
                ->acceptJson()
                ->timeout((int) config('services.openai.transcription_timeout', 120))
                ->attach(
                    'file',
                    $binary,
                    $uploadFilename,
                    ['Content-Type' => $uploadMimeType]
                )
                ->post('audio/transcriptions', [
                    'model' => $model,
                    'language' => $language,
                    'response_format' => 'json',
                    'prompt' => (string) config(
                        'services.openai.transcription_prompt',
                        'Atendimento escolar em portugues do Brasil. Podem aparecer nomes de alunos, responsaveis, turmas, matriculas, departamentos e pagamentos.'
                    ),
                ]);

            if ($response->failed()) {
                $providerErrorMessage = (string) $response->json('error.message', '');

                Log::channel('transcriptions')->warning('OpenAI audio transcription failed response.', [
                    'attachment_id' => $attachment->id,
                    'transcription_id' => $result->id,
                    'conversation_id' => $attachment->conversation_id,
                    'http_status' => $response->status(),
                    'request_id' => $response->header('x-request-id'),
                    'error_type' => $response->json('error.type'),
                    'error_code' => $response->json('error.code'),
                    'error_message' => $providerErrorMessage,
                ]);

                return $this->markFailed(
                    $result,
                    $this->userFacingFailureMessage($response->status(), $providerErrorMessage)
                );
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
                'language' => (string) ($json['language'] ?? $language),
                'segments' => is_array($json['segments'] ?? null) ? $json['segments'] : null,
                'duration_seconds' => is_numeric($json['duration'] ?? null) ? (float) $json['duration'] : null,
                'error_message' => null,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $estimatedCost,
                'processed_at' => now(),
            ])->save();

            Log::channel('transcriptions')->info('OpenAI audio transcription completed.', [
                'attachment_id' => $attachment->id,
                'transcription_id' => $result->id,
                'conversation_id' => $attachment->conversation_id,
                'model' => $resolvedModel,
                'duration_seconds' => $result->duration_seconds,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'total_tokens' => $totalTokens,
                'estimated_cost_usd' => $estimatedCost,
                'request_id' => $response->header('x-request-id'),
            ]);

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
            Log::channel('transcriptions')->error('OpenAI audio transcription threw exception.', [
                'attachment_id' => $attachment->id,
                'transcription_id' => $result->id,
                'conversation_id' => $attachment->conversation_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return $this->markFailed(
                $result,
                'Não foi possível concluir a transcrição agora. Tente novamente em alguns minutos.'
            );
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

        Log::channel('transcriptions')->notice('Audio transcription skipped.', [
            'transcription_id' => $result->id,
            'attachment_id' => $result->conversation_attachment_id,
            'conversation_id' => $result->conversation_id,
            'reason' => $message,
        ]);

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

        Log::channel('transcriptions')->warning('Audio transcription marked as failed.', [
            'transcription_id' => $result->id,
            'attachment_id' => $result->conversation_attachment_id,
            'conversation_id' => $result->conversation_id,
            'reason' => $message,
        ]);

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

    private function normalizeUploadMimeType(string $mimeType): string
    {
        $normalized = strtolower(trim(strtok($mimeType, ';') ?: $mimeType));

        return $normalized !== '' ? $normalized : 'audio/ogg';
    }

    private function transcriptionLanguage(): string
    {
        $language = strtolower(trim((string) config('services.openai.transcription_language', 'pt')));

        if (! preg_match('/^[a-z]{2}$/', $language)) {
            Log::channel('transcriptions')->warning('Invalid transcription language configured; using Portuguese fallback.', [
                'configured_language' => $language,
                'fallback_language' => 'pt',
            ]);

            return 'pt';
        }

        return $language;
    }

    private function resolveUploadFilename(
        ConversationAttachment $attachment,
        string $mimeType,
    ): string {
        $extension = match ($mimeType) {
            'audio/flac' => 'flac',
            'audio/mpeg', 'audio/mpga' => 'mp3',
            'audio/mp4', 'audio/m4a', 'audio/x-m4a' => 'm4a',
            'audio/ogg' => 'ogg',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/webm' => 'webm',
            default => 'ogg',
        };

        $baseName = pathinfo((string) $attachment->display_name, PATHINFO_FILENAME);
        $baseName = trim($baseName) !== '' ? $baseName : 'audio';

        return $baseName.'.'.$extension;
    }

    private function userFacingFailureMessage(int $status, string $providerMessage): string
    {
        $normalizedMessage = strtolower($providerMessage);

        if ($status === 400 && (
            str_contains($normalizedMessage, 'corrupt')
            || str_contains($normalizedMessage, 'unsupported')
            || str_contains($normalizedMessage, 'invalid')
        )) {
            return 'Não conseguimos reconhecer este arquivo de áudio. Verifique se ele reproduz normalmente ou peça ao cliente para enviar um novo áudio.';
        }

        if (in_array($status, [401, 403], true)) {
            return 'A transcrição está temporariamente indisponível por uma configuração do sistema. Avise o administrador.';
        }

        if ($status === 413) {
            return 'Este áudio é muito grande para transcrição. Solicite ao cliente um áudio mais curto.';
        }

        if ($status === 429) {
            return 'O serviço de transcrição está momentaneamente ocupado. Tente novamente em alguns minutos.';
        }

        if ($status >= 500) {
            return 'O serviço de transcrição está temporariamente indisponível. Tente novamente em alguns minutos.';
        }

        return 'Não foi possível transcrever este áudio. Tente novamente; se o problema continuar, solicite um novo áudio ao cliente.';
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
