<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\ConversationMessage;
use App\Models\User;
use App\Services\Templates\MessageTemplateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class TransferNotificationService
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly BusinessHoursService $businessHoursService,
        private readonly MessageTemplateService $messageTemplateService,
        private readonly ConversationAttachmentService $attachmentService,
    ) {
    }

    public function notifyDepartmentTransfer(Conversation $conversation, Department $targetDepartment, ?User $actor, ?string $reason = null): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization']);

        if (! $this->canSendNotifications($conversation)) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada por falta de configuracao da instancia.', [
                'scope' => 'department',
            ]);

            return;
        }

        if (! $this->businessHoursService->isDepartmentOpen($targetDepartment)) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o departamento destino esta fora do horario.', [
                'scope' => 'department',
            ]);

            return;
        }

        $recipients = $targetDepartment->users()
            ->wherePivot('is_active', true)
            ->wherePivotIn('role', ['responsible', 'manager'])
            ->where('users.is_active', true)
            ->get()
            ->filter(fn (User $user) => filled($user->phone) && $this->businessHoursService->isUserAvailable($user))
            ->values();

        if ($recipients->isEmpty()) {
            $this->registerEvent($conversation, $targetDepartment->id, 'conversation.transfer_notification.skipped', 'Nenhum responsavel disponivel para receber notificacao por WhatsApp no departamento destino.', [
                'scope' => 'department',
            ]);

            return;
        }

        $rendered = $this->buildTransferMessage($conversation, $actor, $reason, $targetDepartment->name, null);

        $this->sendNotifications($conversation, $recipients, $rendered, $targetDepartment->id, 'department');
    }

    public function notifyUserTransfer(Conversation $conversation, User $targetUser, ?User $actor, ?string $reason = null): void
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization', 'currentDepartment']);

        if (! $this->canSendNotifications($conversation)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada por falta de configuracao da instancia.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        if (blank($targetUser->phone)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o atendente destino nao possui telefone cadastrado.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        if (! $this->businessHoursService->isUserAvailable($targetUser)) {
            $this->registerEvent($conversation, $conversation->current_department_id, 'conversation.transfer_notification.skipped', 'Notificacao por WhatsApp ignorada porque o atendente destino esta fora do horario configurado.', [
                'scope' => 'user',
                'target_user_id' => $targetUser->id,
            ]);

            return;
        }

        $rendered = $this->buildTransferMessage($conversation, $actor, $reason, $conversation->currentDepartment?->name, $targetUser->name);

        $this->sendNotifications($conversation, collect([$targetUser]), $rendered, $conversation->current_department_id, 'user');
    }

    private function canSendNotifications(Conversation $conversation): bool
    {
        $instance = $conversation->whatsappInstance;

        return (bool) ($instance && $instance->canSendOutboundMessages());
    }

    /**
     * @param Collection<int, User> $recipients
     */
    private function sendNotifications(Conversation $conversation, Collection $recipients, array $rendered, int $departmentId, string $scope): void
    {
        $attachments = $this->collectTransferAttachments($conversation);

        foreach ($recipients as $recipient) {
            $textSent = false;

            try {
                $response = $conversation->whatsappInstance?->isCloudApiProvider()
                    ? $this->whatsAppCloudApiService->sendText(
                        $conversation->whatsappInstance,
                        (string) $recipient->phone,
                        (string) $rendered['body']
                    )
                    : $this->evolutionGoService->sendText(
                        $conversation->whatsappInstance,
                        (string) $recipient->phone,
                        (string) $rendered['body']
                    );

                if (! ($response['ok'] ?? false)) {
                    $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.failed', 'Falha ao notificar destino por WhatsApp.', [
                        'scope' => $scope,
                        'target_user_id' => $recipient->id,
                        'phone' => $recipient->phone,
                        'status' => $response['status'] ?? null,
                    ]);
                } else {
                    $textSent = true;

                    $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.sent', 'Destino notificado por WhatsApp com link do atendimento.', [
                        'scope' => $scope,
                        'target_user_id' => $recipient->id,
                        'phone' => $recipient->phone,
                        'external_message_id' => $response['external_message_id'] ?? null,
                    ]);
                    $this->messageTemplateService->recordUsage(
                        template: $rendered['template'],
                        organizationId: $conversation->organization_id,
                        channel: MessageTemplate::CHANNEL_WHATSAPP,
                        purpose: $rendered['system_key'],
                        recipient: (string) $recipient->phone,
                        conversation: $conversation,
                        user: $recipient,
                        metadata: [
                            'scope' => $scope,
                        ],
                    );
                }
            } catch (Throwable $exception) {
                Log::warning('Transfer WhatsApp notification failed.', [
                    'conversation_id' => $conversation->id,
                    'department_id' => $departmentId,
                    'target_user_id' => $recipient->id,
                    'scope' => $scope,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.failed', 'Falha inesperada ao notificar destino por WhatsApp.', [
                    'scope' => $scope,
                    'target_user_id' => $recipient->id,
                    'phone' => $recipient->phone,
                    'exception' => $exception::class,
                ]);
            }

            if ($attachments->isNotEmpty()) {
                $this->sendAttachmentNotifications($conversation, $recipient, $attachments, $departmentId, $scope, $textSent);
            }
        }
    }

    /**
     * @param Collection<int, ConversationAttachment> $attachments
     */
    private function sendAttachmentNotifications(
        Conversation $conversation,
        User $recipient,
        Collection $attachments,
        int $departmentId,
        string $scope,
        bool $textSent = true
    ): void {
        foreach ($attachments as $attachment) {
            try {
                $attachment = $this->attachmentService->ensureDecryptedContent($attachment);
                $caption = $this->buildAttachmentCaption($attachment);
                $response = $conversation->whatsappInstance?->isCloudApiProvider()
                    ? $this->whatsAppCloudApiService->sendAttachment(
                        $conversation->whatsappInstance,
                        (string) $recipient->phone,
                        $attachment,
                        $caption
                    )
                    : $this->evolutionGoService->sendAttachment(
                        $conversation->whatsappInstance,
                        (string) $recipient->phone,
                        $attachment,
                        $caption
                    );

                if (! ($response['ok'] ?? false)) {
                    $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.attachment_failed', 'Falha ao encaminhar anexo do atendimento por WhatsApp.', [
                        'scope' => $scope,
                        'target_user_id' => $recipient->id,
                        'attachment_id' => $attachment->id,
                        'attachment_name' => $attachment->display_name,
                        'phone' => $recipient->phone,
                        'status' => $response['status'] ?? null,
                    ]);

                    continue;
                }

                $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.attachment_sent', 'Anexo do atendimento encaminhado por WhatsApp ao destino.', [
                    'scope' => $scope,
                    'target_user_id' => $recipient->id,
                    'attachment_id' => $attachment->id,
                        'attachment_name' => $attachment->display_name,
                        'phone' => $recipient->phone,
                        'external_message_id' => $response['external_message_id'] ?? null,
                        'text_notification_sent' => $textSent,
                    ]);
            } catch (Throwable $exception) {
                Log::warning('Transfer WhatsApp attachment notification failed.', [
                    'conversation_id' => $conversation->id,
                    'department_id' => $departmentId,
                    'target_user_id' => $recipient->id,
                    'scope' => $scope,
                    'attachment_id' => $attachment->id,
                    'attachment_name' => $attachment->display_name,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);

                $this->registerEvent($conversation, $departmentId, 'conversation.transfer_notification.attachment_failed', 'Falha inesperada ao encaminhar anexo do atendimento por WhatsApp.', [
                    'scope' => $scope,
                    'target_user_id' => $recipient->id,
                    'attachment_id' => $attachment->id,
                    'attachment_name' => $attachment->display_name,
                    'phone' => $recipient->phone,
                    'exception' => $exception::class,
                ]);
            }
        }
    }

    private function buildTransferMessage(
        Conversation $conversation,
        ?User $actor,
        ?string $reason,
        ?string $departmentName,
        ?string $targetUserName
    ): array {
        $contactName = $conversation->contact?->name ?: 'Contato sem nome';
        $phone = $conversation->contact?->phone ?: '-';
        $lastInboundMessage = trim((string) ($conversation->last_message ?: 'Sem mensagem.'));
        $transferSummary = $this->buildTransferSummary($conversation);
        $recentCustomerMessages = $this->recentCustomerMessages($conversation);
        $recentCustomerSummary = $this->buildRecentCustomerMessagesSummary($recentCustomerMessages);
        $transferAttachments = $this->collectTransferAttachments($conversation);
        $attachmentSummary = $this->buildAttachmentSummary($transferAttachments);

        $portalPath = route('conversations.show', $conversation, false);
        $portalLink = rtrim((string) config('app.url'), '/') . $portalPath;

        $lines = array_filter([
            $targetUserName
                ? 'Atendimento transferido para ' . $targetUserName . '.'
                : 'Atendimento encaminhado para ' . ($departmentName ?: 'o departamento de destino') . '.',
            'Responsavel / aluno(a): ' . $contactName,
            'Telefone: ' . $phone,
            $departmentName ? 'Departamento: ' . $departmentName : null,
            $actor?->name ? 'Encaminhado por: ' . $actor->name : null,
            filled($reason) ? 'Motivo: ' . trim((string) $reason) : null,
            'Resumo do atendimento:',
            $transferSummary,
            $recentCustomerSummary !== null ? 'Ultimas 3 mensagens do cliente/solicitante:' . "\n" . $recentCustomerSummary : null,
            $attachmentSummary !== null ? 'Anexos do atendimento: ' . $attachmentSummary : null,
            'Ultima mensagem: "' . $lastInboundMessage . '"',
            filled($conversation->ai_summary) ? 'Resumo: ' . trim((string) $conversation->ai_summary) : null,
            filled($conversation->ai_sentiment) ? 'Humor do responsavel: ' . trim((string) $conversation->ai_sentiment) : null,
            'Abrir atendimento: ' . $portalLink,
        ]);

        $fallbackBody = implode("\n", $lines);
        $systemKey = $targetUserName ? 'whatsapp.transfer_user' : 'whatsapp.transfer_department';

        $rendered = $this->messageTemplateService->renderSystem(
            organizationId: $conversation->organization_id,
            systemKey: $systemKey,
            channel: MessageTemplate::CHANNEL_WHATSAPP,
            conversation: $conversation,
            user: $actor,
            context: [
                'department_name' => $departmentName ?: '',
                'target_user_name' => $targetUserName ?: '',
                'actor_name' => $actor?->name ?: 'Sistema',
                'reason' => filled($reason) ? trim((string) $reason) : '-',
                'last_inbound_message' => $lastInboundMessage,
                'transfer_summary' => $transferSummary,
                'recent_customer_messages' => $recentCustomerSummary ?? '',
                'transfer_attachments' => $attachmentSummary ?? '',
                'portal_url' => $portalLink,
                'contact_name' => $contactName,
                'contact_phone' => $phone,
                'ai_summary' => trim((string) ($conversation->ai_summary ?: '')),
                'ai_sentiment' => trim((string) ($conversation->ai_sentiment ?: '')),
            ],
        );

        if (blank($rendered['body'] ?? null)) {
            $rendered['body'] = $fallbackBody;
        } elseif (! str_contains((string) $rendered['body'], $transferSummary)) {
            $rendered['body'] = rtrim((string) $rendered['body']);
            $rendered['body'] .= "\nResumo do atendimento:\n" . $transferSummary;
        }

        if ($attachmentSummary !== null && ! str_contains((string) $rendered['body'], 'Anexos do atendimento:')) {
            $rendered['body'] = rtrim((string) $rendered['body']);
            $rendered['body'] .= "\nAnexos do atendimento: " . $attachmentSummary;
        }

        if ($recentCustomerSummary !== null && ! str_contains((string) $rendered['body'], 'Ultimas 3 mensagens do cliente/solicitante:')) {
            $rendered['body'] = rtrim((string) $rendered['body']);
            $rendered['body'] .= "\nUltimas 3 mensagens do cliente/solicitante:\n" . $recentCustomerSummary;
        }

        return $rendered;
    }

    private function buildTransferSummary(Conversation $conversation): string
    {
        $conversation->loadMissing(['messages.senderUser', 'currentDepartment']);

        $summaryLines = [];

        if (filled($conversation->ai_summary)) {
            $summaryLines[] = '- Resumo automatico: ' . $this->truncateLine((string) $conversation->ai_summary, 220);
        }

        if (filled($conversation->ai_sentiment)) {
            $summaryLines[] = '- Humor do responsavel: ' . $this->truncateLine((string) $conversation->ai_sentiment, 80);
        }

        $summaryLines[] = '- Status atual: ' . Conversation::statusLabel($conversation->status);

        if ($conversation->currentDepartment?->name) {
            $summaryLines[] = '- Departamento atual: ' . $conversation->currentDepartment->name;
        }

        foreach ($this->recentCustomerMessages($conversation) as $message) {
            $summaryLines[] = '- ' . $this->messageActorLabel($message) . ': ' . $this->truncateLine($this->messageContentLabel($message), 180);
        }

        $latestAttendantMessage = $this->latestOperationalMessage($conversation);

        if ($latestAttendantMessage) {
            $summaryLines[] = '- ' . $this->messageActorLabel($latestAttendantMessage) . ': ' . $this->truncateLine($this->messageContentLabel($latestAttendantMessage), 180);
        }

        return implode("\n", array_slice($summaryLines, 0, 7));
    }

    /**
     * @return Collection<int, ConversationAttachment>
     */
    private function collectTransferAttachments(Conversation $conversation): Collection
    {
        return $conversation->attachments()
            ->with('message.senderUser')
            ->whereHas('message', function ($query) {
                $query->where('sender_type', '!=', 'system')
                    ->where(function ($messageQuery) {
                        $messageQuery->whereNull('payload->source')
                            ->orWhereNotIn('payload->source', [
                                'customer_department_transfer_notification',
                                'conversation_closure',
                                'ticket_status_update',
                                'ai_transfer_summary',
                            ]);
                    });
            })
            ->orderBy('conversation_message_id')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param Collection<int, ConversationAttachment> $attachments
     */
    private function buildAttachmentSummary(Collection $attachments): ?string
    {
        if ($attachments->isEmpty()) {
            return null;
        }

        return $attachments
            ->map(fn (ConversationAttachment $attachment) => $attachment->display_name ?: $attachment->original_name ?: ('Anexo #' . $attachment->id))
            ->map(fn (string $name) => $this->truncateLine($name, 60))
            ->implode(', ');
    }

    private function buildAttachmentCaption(ConversationAttachment $attachment): ?string
    {
        $label = $attachment->display_name ?: $attachment->original_name ?: ('anexo-' . $attachment->id);
        $messageBody = $this->messageContentLabel($attachment->message);

        if ($messageBody !== '') {
            return $this->truncateLine('Anexo do atendimento: ' . $label . ' | ' . $messageBody, 220);
        }

        return $this->truncateLine('Anexo do atendimento: ' . $label, 220);
    }

    /**
     * @return Collection<int, ConversationMessage>
     */
    private function recentCustomerMessages(Conversation $conversation): Collection
    {
        $conversation->loadMissing(['messages.senderUser', 'messages.attachments']);

        return $conversation->messages
            ->filter(function (ConversationMessage $message) {
                return in_array($message->sender_type, ['contact', 'requester'], true)
                    && (filled($message->body) || $message->attachments->isNotEmpty());
            })
            ->reject(function (ConversationMessage $message) {
                return in_array((string) ($message->payload['source'] ?? ''), [
                    'customer_department_transfer_notification',
                    'conversation_closure',
                    'ticket_status_update',
                    'ai_transfer_summary',
                ], true);
            })
            ->sortByDesc('id')
            ->take(3)
            ->reverse()
            ->values();
    }

    private function buildRecentCustomerMessagesSummary(Collection $messages): ?string
    {
        if ($messages->isEmpty()) {
            return null;
        }

        return $messages
            ->map(fn (ConversationMessage $message) => '- ' . $this->messageActorLabel($message) . ': ' . $this->truncateLine($this->messageContentLabel($message), 180))
            ->implode("\n");
    }

    private function latestOperationalMessage(Conversation $conversation): ?ConversationMessage
    {
        $conversation->loadMissing(['messages.senderUser', 'messages.attachments']);

        return $conversation->messages
            ->filter(function (ConversationMessage $message) {
                return $message->sender_type === 'attendant'
                    && (filled($message->body) || $message->attachments->isNotEmpty());
            })
            ->reject(function (ConversationMessage $message) {
                return in_array((string) ($message->payload['source'] ?? ''), [
                    'customer_department_transfer_notification',
                    'conversation_closure',
                    'ticket_status_update',
                    'ai_transfer_summary',
                ], true);
            })
            ->sortByDesc('id')
            ->first();
    }

    private function messageContentLabel(?ConversationMessage $message): string
    {
        if (! $message) {
            return '';
        }

        $body = trim((string) $message->body);
        $message->loadMissing('attachments');

        $attachmentLabels = $message->attachments
            ->map(fn (ConversationAttachment $attachment) => $attachment->display_name ?: $attachment->original_name ?: ('Anexo #' . $attachment->id))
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

    private function messageActorLabel(ConversationMessage $message): string
    {
        return match ($message->sender_type) {
            'contact' => 'Responsavel',
            'attendant' => $message->senderUser?->name ? 'Atendente ' . $message->senderUser->name : 'Atendente',
            'requester' => $message->senderUser?->name ? 'Solicitante ' . $message->senderUser->name : 'Solicitante',
            default => $message->senderUser?->name ?: 'Sistema',
        };
    }

    private function truncateLine(string $value, int $limit): string
    {
        $singleLine = preg_replace('/\s+/', ' ', trim($value)) ?: '';

        return Str::limit($singleLine, $limit, '...');
    }

    private function registerEvent(Conversation $conversation, int $departmentId, string $eventType, string $description, array $metadata = []): void
    {
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $departmentId,
            'event_type' => $eventType,
            'description' => $description,
            'metadata' => $metadata,
        ]);
    }
}
