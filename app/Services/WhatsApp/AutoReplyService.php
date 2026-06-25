<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoReplyService
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessageService $messageService,
        private readonly AutomationSettingsService $settingsService,
        private readonly OutboundMessageRetryService $outboundMessageRetryService,
    ) {
    }

    public function sendForIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage, array $messageData): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance']);

        if (! $this->shouldAttemptAutoReply($conversation, $messageData)) {
            return;
        }

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);
        $cooldownMinutes = (int) $settings['auto_reply_cooldown_minutes'];

        if ($this->hasRecentAutoReplyAttempt($conversation, $cooldownMinutes)) {
            return;
        }

        $messageBody = $this->settingsService->renderTemplate((string) $settings['auto_reply_message'], $conversation);

        $message = $this->messageService->createSystemOutboundMessage($conversation, $messageBody, [
            'trigger_message_id' => $inboundMessage->id,
        ]);
        $instance = $conversation->whatsappInstance;

        try {
            $response = $instance?->isCloudApiProvider()
                ? $this->whatsAppCloudApiService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $inboundMessage->contact_phone),
                    $messageBody
                )
                : $this->evolutionGoService->sendText(
                    $instance,
                    (string) ($conversation->contact?->phone ?? $inboundMessage->contact_phone),
                    $messageBody
                );

            if (! $response['ok']) {
                $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                    'O provider WhatsApp retornou erro ao enviar a resposta automatica.',
                    $response['status'] ?? null,
                    $response['body'] ?? null
                );
                $this->messageService->markAsFailed($message, $errorPayload);
                $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'auto_reply.auto_retry.scheduled');
                $this->registerFailedEvent($conversation, $message, 'Falha ao enviar resposta automatica pelo provider WhatsApp.');

                return;
            }

            $this->messageService->markAsSent($message, $response);
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => 'auto_reply.sent',
                'description' => 'Resposta automatica enviada ao contato.',
                'metadata' => [
                    'message_id' => $message->id,
                    'trigger_message_id' => $inboundMessage->id,
                    'cooldown_minutes' => $cooldownMinutes,
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Auto reply failed.', [
                'conversation_id' => $conversation->id,
                'message_id' => $message->id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            $errorPayload = $this->evolutionGoService->sanitizedErrorPayload(
                'Falha inesperada ao enviar resposta automatica.',
                null,
                [
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]
            );
            $this->messageService->markAsFailed($message, $errorPayload);
            $this->outboundMessageRetryService->scheduleIfEligible($message->refresh(), $errorPayload, 'auto_reply.auto_retry.scheduled');
            $this->registerFailedEvent($conversation, $message, 'Falha inesperada ao enviar resposta automatica.');
        }
    }

    public static function defaultSettings(): array
    {
        return AutomationSettingsService::defaultSettings();
    }

    private function shouldAttemptAutoReply(Conversation $conversation, array $messageData): bool
    {
        $settings = $this->settingsService->resolve($conversation->whatsappInstance);

        return (bool) $settings['auto_reply_enabled']
            && ! ($messageData['from_me'] ?? false)
            && ! ($messageData['is_group'] ?? false)
            && ! (bool) ($conversation->metadata['awaiting_department_selection'] ?? false)
            && ! (bool) ($conversation->metadata['awaiting_internal_audience_choice'] ?? false)
            && ! (bool) ($conversation->metadata['awaiting_internal_registration'] ?? false)
            && ! (bool) ($conversation->metadata['awaiting_internal_department_selection'] ?? false)
            && $conversation->whatsappInstance
            && $conversation->whatsappInstance->canSendOutboundMessages();
    }

    private function hasRecentAutoReplyAttempt(Conversation $conversation, int $cooldownMinutes): bool
    {
        if ($cooldownMinutes <= 0) {
            return false;
        }

        return $conversation->messages()
            ->where('direction', 'outbound')
            ->where('sender_type', 'system')
            ->whereIn('payload->source', ['auto_reply', 'department_selection'])
            ->where('created_at', '>=', now()->subMinutes($cooldownMinutes))
            ->exists();
    }

    private function registerFailedEvent(Conversation $conversation, ConversationMessage $message, string $description): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'event_type' => 'auto_reply.failed',
            'description' => $description,
            'metadata' => [
                'message_id' => $message->id,
            ],
        ]);
    }
}
