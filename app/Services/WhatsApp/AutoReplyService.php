<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\Messaging\ConversationCooldownKey;
use App\Services\Messaging\ConversationCooldownPolicy;
use App\Services\Messaging\GovernorMode;
use App\Services\Messaging\GovernorPolicyId;
use App\Services\Messaging\GovernorScopeResolver;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutoReplyService
{
    public function __construct(
        private readonly MessageService $messageService,
        private readonly OutboundIntentService $outboundIntents,
        private readonly AutomationSettingsService $settingsService,
        private readonly ConversationCooldownPolicy $cooldowns,
        private readonly GovernorScopeResolver $governorScopes,
    ) {}

    public function sendForIncomingMessage(Conversation $conversation, ConversationMessage $inboundMessage, array $messageData): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance']);

        if (! $this->shouldAttemptAutoReply($conversation, $messageData)) {
            return;
        }

        $settings = $this->settingsService->resolve($conversation->whatsappInstance);
        if ($settings['reduce_redundant_reception_messages'] && $this->hasReceptionInCurrentCycle($conversation)) {
            return;
        }

        $cooldownMinutes = (int) $settings['auto_reply_cooldown_minutes'];

        $cooldownSeconds = max(0, $cooldownMinutes * 60);
        $canonicalCooldownEnabled = $this->governorScopes->resolveScope(
            (int) $conversation->organization_id,
            (int) $conversation->whatsapp_instance_id,
        )->policyMode(GovernorPolicyId::Cooldown) === GovernorMode::Enforce;
        if (! $canonicalCooldownEnabled
            && $this->cooldowns->isActive($conversation, ConversationCooldownKey::AutoReply, $cooldownSeconds)) {
            return;
        }

        $messageBody = $this->settingsService->renderTemplate((string) $settings['auto_reply_message'], $conversation);

        $message = $this->outboundIntents->createSystemText(
            $conversation,
            $messageBody,
            OutboundMessageSource::Bot,
            OutboundMessagePurpose::Conversation,
            [
                'source' => 'auto_reply',
                'trigger_message_id' => $inboundMessage->id,
                'cooldown_key' => ConversationCooldownKey::AutoReply->value,
                'cooldown_seconds' => $cooldownSeconds,
            ],
        );

        try {
            $this->outboundIntents->request($message);
            $message->refresh();

            if ($message->status === 'failed') {
                $this->registerFailedEvent($conversation, $message, 'Falha ao enviar resposta automatica pelo provider WhatsApp.');

                return;
            }

            $deliveryUncertain = (bool) ($message->payload['delivery_uncertain'] ?? false);
            $conversation->events()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $message->department_id ?? $conversation->current_department_id,
                'event_type' => $deliveryUncertain
                    ? 'auto_reply.delivery_uncertain'
                    : ($message->status === 'sent' ? 'auto_reply.sent' : 'auto_reply.send_requested'),
                'description' => $deliveryUncertain
                    ? 'Resultado do envio automatico incerto; aguardando conciliacao sem retransmitir.'
                    : ($message->status === 'sent'
                        ? 'Resposta automatica enviada ao contato.'
                        : 'Envio da resposta automatica solicitado.'),
                'metadata' => [
                    'message_id' => $message->id,
                    'trigger_message_id' => $inboundMessage->id,
                    'cooldown_minutes' => $cooldownMinutes,
                    'requires_reconciliation' => $deliveryUncertain,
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

            $this->messageService->markAsFailed($message, [
                'reason' => 'canonical_outbound_pipeline_failed',
                'exception' => $exception::class,
            ]);
            $this->registerFailedEvent($conversation, $message, 'Falha inesperada ao enviar resposta automatica.');
        }
    }

    public static function defaultSettings(): array
    {
        return AutomationSettingsService::defaultSettings();
    }

    private function hasReceptionInCurrentCycle(Conversation $conversation): bool
    {
        $lastReopenId = $conversation->events()->where('organization_id', $conversation->organization_id)
            ->where('event_type', 'conversation.reopened')->max('id') ?? 0;

        return $conversation->events()->where('organization_id', $conversation->organization_id)
            ->where('id', '>', $lastReopenId)
            ->whereIn('event_type', ['conversation.department_selected', 'conversation.internal_department_selected'])
            ->exists();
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
