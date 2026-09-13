<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\Events\EventSalesFlowService;
use App\Services\Notifications\PortalNotificationService;
use App\Services\Payments\PaymentFlowService;
use App\Services\Payments\SalesMenuService;
use App\Services\WhatsApp\AutoReplyService;
use App\Services\WhatsApp\ContactService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationService;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\InternalServiceFlowService;
use App\Services\WhatsApp\KeywordRoutingService;
use App\Services\WhatsApp\MessageService;
use Illuminate\Support\Facades\Log;
use Throwable;

class IncomingMessageProcessor
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
        private readonly ContactService $contactService,
        private readonly ConversationService $conversationService,
        private readonly MessageService $messageService,
        private readonly ConversationAttachmentService $attachmentService,
        private readonly DepartmentSelectionService $departmentSelectionService,
        private readonly InternalServiceFlowService $internalServiceFlowService,
        private readonly KeywordRoutingService $keywordRoutingService,
        private readonly AutoReplyService $autoReplyService,
        private readonly PortalNotificationService $portalNotificationService,
        private readonly PaymentFlowService $paymentFlowService,
        private readonly SalesMenuService $salesMenuService,
        private readonly EventSalesFlowService $eventSalesFlowService,
    ) {}

    public function process(ConversationMessage $message, array $messageData): void
    {
        $organization = $message->conversation->organization;
        if (! $organization->hasFeature('conversations') || ($organization->settings['automation_engine'] ?? 'internal') === 'external') {
            $this->dispatchAttachmentCaptureIfNeeded($message->id);
            $this->notifyPortalAboutNewArrivalIfNeeded($message->conversation);

            return;
        }
        $result = ['message' => $message, 'conversation' => $message->conversation, 'contact' => $message->conversation->contact];
        if ($this->internalServiceFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->departmentSelectionService->handleIncomingMessage($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->eventSalesFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->salesMenuService->handleIncomingMessage($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->paymentFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->eventSalesFlowService->promptIfEligible($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->salesMenuService->promptMenuIfEligible($result['conversation'], $result['message'])) {
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            return;
        }

        if ($this->keywordRoutingService->routeForIncomingMessage($result['conversation'], $result['message'])) {
            $routedConversation = $result['conversation']->fresh(['currentDepartment', 'contact', 'whatsappInstance']);

            if ($routedConversation && $this->eventSalesFlowService->promptIfEligible($routedConversation, $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return;
            }

            if ($routedConversation && $this->salesMenuService->promptMenuIfEligible($routedConversation, $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return;
            }
        }
        $this->notifyPortalAboutNewArrivalIfNeeded($result['conversation']);
        $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

        (function () use ($result, $messageData) {
            $conversation = Conversation::query()->find($result['conversation']->id);
            $message = ConversationMessage::query()->find($result['message']->id);

            if (! $conversation || ! $message) {
                return;
            }

            $this->autoReplyService->sendForIncomingMessage($conversation, $message, $messageData);
        })();

    }

    private function dispatchAttachmentCaptureIfNeeded(int $messageId): void
    {
        (function () use ($messageId) {
            $message = ConversationMessage::query()->find($messageId);

            if (! $message || blank($message->media_url)) {
                return;
            }

            try {
                $this->attachmentService->captureInboundAttachment($message);
            } catch (Throwable $exception) {
                Log::warning('Failed to capture inbound attachment.', [
                    'message_id' => $messageId,
                    'conversation_id' => $message->conversation_id,
                    'exception' => $exception::class,
                    'error' => $exception->getMessage(),
                ]);
            }
        })();
    }

    private function notifyPortalAboutNewArrivalIfNeeded(Conversation $conversation): void
    {
        $conversation->loadMissing(['contact', 'currentDepartment.users']);

        $metadata = $conversation->metadata ?? [];

        if (($metadata['service_audience'] ?? 'external') === 'internal') {
            return;
        }

        if (! $this->wasStartedForIncomingMessage($conversation)) {
            return;
        }

        $recipients = $conversation->currentDepartment?->users()
            ->wherePivot('is_active', true)
            ->where('users.is_active', true)
            ->get() ?? collect();

        if ($recipients->isEmpty()) {
            return;
        }

        $subject = $conversation->contact?->name ?: 'Novo contato';
        $departmentName = $conversation->currentDepartment?->name ?: 'seu departamento';

        $this->portalNotificationService->notifyUsers(
            $recipients,
            'Novo atendimento no seu departamento',
            $subject.' iniciou um novo atendimento para '.$departmentName.'.',
            route('conversations.show', $conversation),
            'atendimento',
            'green',
            [
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
            ]
        );
    }

    private function wasStartedForIncomingMessage(Conversation $conversation): bool
    {
        return $conversation->events()
            ->whereIn('event_type', ['conversation.created', 'conversation.reopened'])
            ->where('created_at', '>=', now()->subMinutes(2))
            ->where(function ($query) {
                $query->where('metadata->source', 'webhook')
                    ->orWhereNull('metadata');
            })
            ->exists();
    }
}
