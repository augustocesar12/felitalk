<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\WhatsappInstance;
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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EvolutionGoWebhookController extends Controller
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

    public function handle(Request $request): JsonResponse
    {
        $authorization = $this->authorizeWebhook($request);

        if ($authorization !== true) {
            return $authorization;
        }

        try {
            $payload = $request->all();
            $eventName = strtolower((string) ($payload['event'] ?? $payload['data']['event'] ?? ''));

            if (in_array($eventName, ['messages.update', 'message.update'], true)) {
                return $this->handleMessageStatusWebhook($payload);
            }

            $messageData = $this->evolutionGoService->parseIncomingMessage($payload);

            if (empty($messageData['instance_key']) && empty($messageData['instance_name'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Webhook payload does not include an instance identifier.',
                ], 422);
            }

            if (! $this->evolutionGoService->shouldProcessIncomingMessage($messageData)) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'unsupported_event',
                ]);
            }

            $instance = $this->findWhatsappInstance($messageData);

            if (! $instance) {
                Log::warning('Evolution Go webhook received for unknown instance.', [
                    'instance_key' => $messageData['instance_key'],
                    'instance_name' => $messageData['instance_name'],
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'WhatsApp instance not found.',
                ], 404);
            }

            if ($this->messageService->isDuplicate($instance->organization_id, $messageData['external_message_id'], $instance->id)) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                ]);
            }

            if ($messageData['from_me'] || $messageData['is_group']) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => $messageData['from_me'] ? 'from_me' : 'group',
                ]);
            }

            $result = DB::transaction(function () use ($instance, $messageData) {
                $contact = $this->contactService->findOrCreateFromWhatsapp($instance->organization, $messageData);
                $conversation = $this->conversationService->findOrCreateForIncomingMessage($contact, $instance, $messageData);
                $message = $this->messageService->createInboundMessage($conversation, $messageData);

                $this->conversationService->registerMessageReceived($conversation, $message);

                return compact('contact', 'conversation', 'message');
            });

            if ($this->internalServiceFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->departmentSelectionService->handleIncomingMessage($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->eventSalesFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->salesMenuService->handleIncomingMessage($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->paymentFlowService->handleIncomingMessage($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->eventSalesFlowService->promptIfEligible($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->salesMenuService->promptMenuIfEligible($result['conversation'], $result['message'])) {
                $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                return response()->json([
                    'success' => true,
                    'contact_id' => $result['contact']->id,
                    'conversation_id' => $result['conversation']->id,
                    'message_id' => $result['message']->id,
                ]);
            }

            if ($this->keywordRoutingService->routeForIncomingMessage($result['conversation'], $result['message'])) {
                $routedConversation = $result['conversation']->fresh(['currentDepartment', 'contact', 'whatsappInstance']);

                if ($routedConversation && $this->eventSalesFlowService->promptIfEligible($routedConversation, $result['message'])) {
                    $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                    return response()->json([
                        'success' => true,
                        'contact_id' => $result['contact']->id,
                        'conversation_id' => $routedConversation->id,
                        'message_id' => $result['message']->id,
                    ]);
                }

                if ($routedConversation && $this->salesMenuService->promptMenuIfEligible($routedConversation, $result['message'])) {
                    $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

                    return response()->json([
                        'success' => true,
                        'contact_id' => $result['contact']->id,
                        'conversation_id' => $routedConversation->id,
                        'message_id' => $result['message']->id,
                    ]);
                }
            }
            $this->notifyPortalAboutNewArrivalIfNeeded($result['conversation']);
            $this->dispatchAttachmentCaptureIfNeeded($result['message']->id);

            dispatch(function () use ($result, $messageData) {
                $conversation = Conversation::query()->find($result['conversation']->id);
                $message = ConversationMessage::query()->find($result['message']->id);

                if (! $conversation || ! $message) {
                    return;
                }

                $this->autoReplyService->sendForIncomingMessage($conversation, $message, $messageData);
            })->afterResponse();

            return response()->json([
                'success' => true,
                'contact_id' => $result['contact']->id,
                'conversation_id' => $result['conversation']->id,
                'message_id' => $result['message']->id,
            ]);
        } catch (Throwable $exception) {
            Log::error('Failed to process Evolution Go webhook.', [
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process webhook.',
            ], 500);
        }
    }

    private function handleMessageStatusWebhook(array $payload): JsonResponse
    {
        $instance = $this->findWhatsappInstanceFromArray($payload);

        if (! $instance) {
            Log::warning('Evolution Go status webhook received for unknown instance.', [
                'instance' => $payload['instance'] ?? null,
                'instance_key' => $payload['instance_key'] ?? null,
                'instance_name' => $payload['instance_name'] ?? null,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'WhatsApp instance not found.',
            ], 404);
        }

        $data = $payload['data'] ?? [];
        $remoteJid = $data['key']['remoteJid']
            ?? $data['remoteJid']
            ?? $payload['sender']
            ?? null;
        $phone = $this->evolutionGoService->normalizePhone((string) ($remoteJid ?? ''));

        if ($phone === '') {
            return response()->json([
                'success' => true,
                'ignored' => true,
                'reason' => 'missing_phone',
            ]);
        }

        $message = $this->messageService->syncOutboundStatusFromWebhook($instance, $payload, $phone);

        return response()->json([
            'success' => true,
            'updated' => (bool) $message,
            'message_id' => $message?->id,
        ]);
    }

    private function authorizeWebhook(Request $request): JsonResponse|bool
    {
        $expectedSecret = (string) config('services.evolution_go.webhook_secret', '');

        if (blank($expectedSecret)) {
            return response()->json([
                'success' => false,
                'message' => 'Webhook secret is not configured.',
            ], 503);
        }

        $providedSecret = $request->header('X-Webhook-Secret');

        if (blank($providedSecret)) {
            $authorization = $request->header('Authorization');

            if (is_string($authorization) && Str::startsWith($authorization, 'Bearer ')) {
                $providedSecret = Str::after($authorization, 'Bearer ');
            }
        }

        if (is_string($providedSecret) && hash_equals($expectedSecret, $providedSecret)) {
            return true;
        }

        $instance = $this->findWhatsappInstanceFromRequest($request);
        $payloadApiKey = $request->input('apikey') ?? $request->input('api_key');

        if (
            $instance
            && is_string($payloadApiKey)
            && $payloadApiKey !== ''
            && hash_equals((string) $instance->api_key, $payloadApiKey)
        ) {
            return true;
        }

        if (! is_string($providedSecret) || ! hash_equals($expectedSecret, $providedSecret)) {
            Log::warning('Unauthorized Evolution Go webhook request.', [
                'instance_hint' => [
                    'instance' => $request->input('instance'),
                    'instance_key' => $request->input('instance_key'),
                    'instance_name' => $request->input('instance_name'),
                    'data_instance' => $request->input('data.instance'),
                    'data_instance_key' => $request->input('data.instance_key'),
                    'data_instance_name' => $request->input('data.instance_name'),
                ],
                'event' => $request->input('event') ?? $request->input('data.event'),
                'has_secret_header' => filled($request->header('X-Webhook-Secret')),
                'has_authorization_header' => filled($request->header('Authorization')),
                'has_payload_apikey' => filled($payloadApiKey),
                'resolved_instance_id' => $instance?->id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unauthorized webhook request.',
            ], 401);
        }

        return true;
    }

    private function findWhatsappInstance(array $messageData): ?WhatsappInstance
    {
        return WhatsappInstance::query()
            ->where(function ($query) use ($messageData) {
                if (! empty($messageData['instance_key'])) {
                    $query->orWhere('instance_key', $messageData['instance_key']);
                }

                if (! empty($messageData['instance_name'])) {
                    $query->orWhere('name', $messageData['instance_name']);
                }
            })
            ->where('is_active', true)
            ->first();
    }

    private function findWhatsappInstanceFromRequest(Request $request): ?WhatsappInstance
    {
        return $this->findWhatsappInstanceFromArray($request->all());
    }

    private function findWhatsappInstanceFromArray(array $payload): ?WhatsappInstance
    {
        $data = $payload['data'] ?? [];

        return $this->findWhatsappInstance([
            'instance_key' => $payload['instance']
                ?? $payload['instanceKey']
                ?? $payload['instance_key']
                ?? $data['instance']
                ?? $data['instanceKey']
                ?? null,
            'instance_name' => $payload['instanceName']
                ?? $payload['instance_name']
                ?? $payload['name']
                ?? $data['instanceName']
                ?? $data['instance_name']
                ?? null,
        ]);
    }

    private function dispatchAttachmentCaptureIfNeeded(int $messageId): void
    {
        dispatch(function () use ($messageId) {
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
        })->afterResponse();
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
