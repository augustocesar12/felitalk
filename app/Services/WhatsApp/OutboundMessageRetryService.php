<?php

namespace App\Services\WhatsApp;

use App\Jobs\RetryWhatsappOutboundMessage;
use App\Models\ConversationMessage;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Log;
use Throwable;

class OutboundMessageRetryService
{
    private const MAX_AUTO_RETRIES = 2;

    /**
     * @var array<int, int>
     */
    private const RETRY_DELAYS_SECONDS = [
        1 => 60,
        2 => 300,
    ];

    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessageService $messageService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly MessagingAccessPolicy $access,
        private readonly TenantContext $tenants,
    ) {}

    public function scheduleIfEligible(ConversationMessage $message, array $failurePayload, string $eventType = 'message.auto_retry.scheduled'): bool
    {
        if (! $this->shouldAutoRetry($failurePayload)) {
            if ($this->failureClass($failurePayload) === 'outcome_unknown') {
                $message->forceFill(['payload' => array_merge($message->payload ?? [], [
                    'delivery_uncertain' => true, 'requires_reconciliation' => true,
                ])])->save();
            }

            return false;
        }

        if (! $this->tenants->hasTenant() || $this->tenants->id() !== (int) $message->organization_id) {
            // HTTP callers have a tenant context; workers must carry it explicitly.
            return false;
        }

        $attempt = ((int) ($message->payload['auto_retry']['attempts'] ?? 0)) + 1;

        if ($attempt > self::MAX_AUTO_RETRIES) {
            return false;
        }

        $delaySeconds = self::RETRY_DELAYS_SECONDS[$attempt] ?? 300;

        $message->forceFill([
            'payload' => array_merge($message->payload ?? [], [
                'delivery_uncertain' => false,
                'requires_reconciliation' => false,
                'auto_retry' => [
                    'attempts' => $attempt,
                    'max_attempts' => self::MAX_AUTO_RETRIES,
                    'scheduled' => true,
                    'last_delay_seconds' => $delaySeconds,
                    'scheduled_at' => now()->toISOString(),
                ],
            ]),
        ])->save();

        $message->conversation?->events()->create([
            'organization_id' => $message->organization_id,
            'department_id' => $message->department_id,
            'event_type' => $eventType,
            'description' => 'Reenvio automatico agendado apos falha transitoria.',
            'metadata' => [
                'message_id' => $message->id,
                'attempt' => $attempt,
                'delay_seconds' => $delaySeconds,
            ],
        ]);

        $job = (new RetryWhatsappOutboundMessage($message->id, (int) $message->organization_id))
            ->onConnection($this->retryConnection())
            ->delay(now()->addSeconds($delaySeconds));

        dispatch($job)->afterResponse();

        return true;
    }

    public function processRetry(ConversationMessage $message): void
    {
        $message->loadMissing(['conversation.contact', 'conversation.whatsappInstance']);

        if ($message->direction !== 'outbound') {
            return;
        }

        if (in_array($message->status, ['sent', 'read', 'sent_simulated', 'sending'], true)
            || ($message->payload['delivery_uncertain'] ?? false)) {
            return;
        }

        $conversation = $message->conversation;
        $instance = $conversation?->whatsappInstance;

        if (! $conversation || ! $instance || $conversation->organization_id !== $message->organization_id
            || $instance->organization_id !== $message->organization_id
            || ! $instance->canSendOutboundMessages() || ! $this->access->allows($instance, true)) {
            return;
        }

        $message->forceFill([
            // A worker crash after provider acceptance must not replay this send.
            'status' => 'sending',
            'payload' => array_merge($message->payload ?? [], [
                'delivery_uncertain' => true,
                'requires_reconciliation' => true,
                'auto_retry' => array_merge($message->payload['auto_retry'] ?? [], [
                    'in_progress_at' => now()->toISOString(),
                    'scheduled' => false,
                ]),
            ]),
            'sent_at' => now(),
        ])->save();

        try {
            $response = $this->sendViaProvider($message);

            if (! $response['ok']) {
                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    'A Evolution Go retornou erro ao reenviar a mensagem automaticamente.',
                    $response['status'] ?? null,
                    $response['body'] ?? null
                );

                $this->messageService->markAsFailed($message, $errorPayload);
                if ($this->failureClass($errorPayload) === 'permanent_failure') {
                    $message->forceFill(['payload' => array_merge($message->payload ?? [], [
                        'delivery_uncertain' => false, 'requires_reconciliation' => false,
                    ])])->save();
                }
                $this->registerRetryFailure($message, 'message.auto_retry.failed');
                $this->scheduleIfEligible($message->refresh(), $errorPayload, 'message.auto_retry.rescheduled');

                return;
            }

            $this->messageService->markAsSent($message, $response);
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => 'message.auto_retry.sent',
                'description' => 'Mensagem reenviada automaticamente com sucesso.',
                'metadata' => [
                    'message_id' => $message->id,
                    'attempt' => (int) ($message->payload['auto_retry']['attempts'] ?? 1),
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Automatic WhatsApp retry failed.', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'whatsapp_instance_id' => $message->whatsapp_instance_id,
                'provider' => $instance?->provider,
                'exception' => $exception::class,
            ]);

            $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                'Falha inesperada ao reenviar a mensagem automaticamente.',
                null,
                [
                    'exception' => $exception::class,
                ]
            );

            $this->messageService->markAsFailed($message, $errorPayload);
            $this->registerRetryFailure($message, 'message.auto_retry.failed');
            $this->scheduleIfEligible($message->refresh(), $errorPayload, 'message.auto_retry.rescheduled');
        }
    }

    /**
     * @param  array<string, mixed>  $failurePayload
     */
    private function shouldAutoRetry(array $failurePayload): bool
    {
        return $this->failureClass($failurePayload) === 'retryable_safe';
    }

    public function failureClass(array $failurePayload): string
    {
        if (($failurePayload['failure_class'] ?? null) === 'retryable_safe') {
            return 'retryable_safe';
        }
        if (($failurePayload['failure_class'] ?? null) === 'outcome_unknown') {
            return 'outcome_unknown';
        }
        $status = (int) ($failurePayload['status'] ?? data_get($failurePayload, 'body.status') ?? 0);
        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
            return 'permanent_failure';
        }

        // HTTP 408/429/5xx and transport timeouts do not prove non-delivery.
        return 'outcome_unknown';
    }

    private function registerRetryFailure(ConversationMessage $message, string $eventType): void
    {
        $message->conversation?->events()->create([
            'organization_id' => $message->organization_id,
            'department_id' => $message->department_id,
            'event_type' => $eventType,
            'description' => 'Falha no reenvio automatico da mensagem.',
            'metadata' => [
                'message_id' => $message->id,
                'attempt' => (int) ($message->payload['auto_retry']['attempts'] ?? 1),
            ],
        ]);
    }

    private function retryConnection(): string
    {
        $defaultConnection = (string) config('queue.default', 'database');

        return $defaultConnection === 'sync'
            ? 'database'
            : $defaultConnection;
    }

    private function sendViaProvider(ConversationMessage $message): array
    {
        $message->loadMissing(['conversation.contact', 'conversation.whatsappInstance', 'attachments']);
        $conversation = $message->conversation;
        $instance = $conversation?->whatsappInstance;

        if (! $conversation || ! $instance) {
            throw new \RuntimeException('Conversa ou instancia WhatsApp indisponivel para reenvio.');
        }

        if ($message->message_type === 'text') {
            return $instance->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $message->contact_phone),
                    (string) $message->body,
                    $message->reply_to_external_message_id,
                )
                : $this->evolutionGoService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $message->contact_phone),
                    (string) $message->body,
                    $message->reply_to_external_message_id,
                    data_get($message->payload, 'reply_context.participant'),
                    data_get($message->payload, 'reply_context.body'),
                );
        }

        return $instance->isCloudApiProvider()
            ? $this->whatsAppCloudApiService->sendAttachment(
                $instance,
                (string) ($conversation->contact?->phone ?? $message->contact_phone),
                $this->attachmentService->resolveAttachmentOrFail($message),
                $message->body,
                $message->reply_to_external_message_id,
            )
            : $this->evolutionGoService->sendAttachment(
                $instance,
                (string) ($conversation->contact?->phone ?? $message->contact_phone),
                $this->attachmentService->resolveAttachmentOrFail($message),
                $message->body,
                $message->reply_to_external_message_id,
                data_get($message->payload, 'reply_context.participant'),
                data_get($message->payload, 'reply_context.body'),
            );
    }
}
