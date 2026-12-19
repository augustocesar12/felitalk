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
use App\Services\WhatsApp\ExternalWhatsAppMessageService;
use App\Services\WhatsApp\InternalServiceFlowService;
use App\Services\WhatsApp\KeywordRoutingService;
use App\Services\WhatsApp\MessageService;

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
        private readonly ConversationAutomationStateResolver $automationStates,
    ) {}

    public function process(ConversationMessage $message, array $messageData): void
    {
        $this->attachmentService->queueInboundCapture($message);

        if (ExternalWhatsAppMessageService::humanHandoffActive($message->conversation()->first())) {
            $this->notifyPortalAboutNewArrivalIfNeeded($message->conversation);

            return;
        }
        $organization = $message->conversation->organization;
        if (! $organization->hasFeature('conversations') || ($organization->settings['automation_engine'] ?? 'internal') === 'external') {
            $this->notifyPortalAboutNewArrivalIfNeeded($message->conversation);

            return;
        }
        if ($this->automationStates->resolve($message->conversation, refresh: true) === ConversationAutomationState::HumanActive) {
            return;
        }

        $result = ['message' => $message, 'conversation' => $message->conversation, 'contact' => $message->conversation->contact];
        if ($this->internalServiceFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            return;
        }

        $initialReception = filled($result['conversation']->metadata['department_selection_reception_cycle'] ?? null)
            && blank($result['conversation']->metadata['department_selection_prompted_at'] ?? null);
        if ($this->departmentSelectionService->handleIncomingMessage($result['conversation'], $result['message'])) {
            if ($initialReception) {
                $this->notifyPortalAboutNewArrivalIfNeeded($result['conversation']);
            }

            return;
        }

        if ($this->eventSalesFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            return;
        }

        if ($this->salesMenuService->handleIncomingMessage($result['conversation'], $result['message'])) {
            return;
        }

        if ($this->paymentFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
            return;
        }

        if ($this->eventSalesFlowService->promptIfEligible($result['conversation'], $result['message'])) {
            return;
        }

        if ($this->salesMenuService->promptMenuIfEligible($result['conversation'], $result['message'])) {
            return;
        }

        if ($this->keywordRoutingService->routeForIncomingMessage($result['conversation'], $result['message'])) {
            $routedConversation = $result['conversation']->fresh(['currentDepartment', 'contact', 'whatsappInstance']);

            if ($routedConversation && $this->eventSalesFlowService->promptIfEligible($routedConversation, $result['message'])) {
                return;
            }

            if ($routedConversation && $this->salesMenuService->promptMenuIfEligible($routedConversation, $result['message'])) {
                return;
            }
        }
        $this->notifyPortalAboutNewArrivalIfNeeded($result['conversation']);

        (function () use ($result, $messageData) {
            $conversation = Conversation::query()->find($result['conversation']->id);
            $message = ConversationMessage::query()->find($result['message']->id);

            if (! $conversation || ! $message) {
                return;
            }

            $this->autoReplyService->sendForIncomingMessage($conversation, $message, $messageData);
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
