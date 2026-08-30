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
use App\Services\WhatsApp\InternalServiceFlowService;
use App\Services\WhatsApp\KeywordRoutingService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppCloudApiWebhookController extends Controller
{
    public function __construct(
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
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

    public function verify(Request $request)
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($mode !== 'subscribe' || $token === '') {
            return response('Invalid verification request.', 403);
        }

        $instance = $this->findInstanceByVerifyToken($token);

        if (! $instance) {
            return response('Verification token not found.', 403);
        }

        return response($challenge, 200);
    }

    public function handle(Request $request): JsonResponse
    {
        try {
            $payload = $request->all();

            if ($this->hasStatuses($payload)) {
                return $this->handleStatusWebhook($payload, $request);
            }

            $messageData = $this->whatsAppCloudApiService->parseIncomingMessage($payload);

            if (! $this->whatsAppCloudApiService->shouldProcessIncomingMessage($messageData)) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'unsupported_event',
                ]);
            }

            $instance = $this->findInstanceByPhoneNumberId((string) ($messageData['phone_number_id'] ?? ''), true);

            if (! $instance) {
                Log::warning('WhatsApp Cloud API webhook received for unknown phone number ID.', [
                    'phone_number_id' => $messageData['phone_number_id'] ?? null,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'WhatsApp instance not found.',
                ], 404);
            }

            if (! $this->isAuthorizedSignature($request, $instance)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized webhook request.',
                ], 401);
            }

            if ($this->messageService->isDuplicate($instance->organization_id, $messageData['external_message_id'], $instance->id)) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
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
            Log::error('Failed to process WhatsApp Cloud API webhook.', [
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process webhook.',
            ], 500);
        }
    }

    private function handleStatusWebhook(array $payload, Request $request): JsonResponse
    {
        $statusNode = $payload['entry'][0]['changes'][0]['value']['statuses'][0] ?? [];
        $phoneNumberId = (string) ($payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? '');
        $instance = $this->findInstanceByPhoneNumberId($phoneNumberId, true);

        if (! $instance) {
            Log::warning('WhatsApp Cloud API status webhook received for unknown phone number ID.', [
                'phone_number_id' => $phoneNumberId,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'WhatsApp instance not found.',
            ], 404);
        }

        if (! $this->isAuthorizedSignature($request, $instance)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized webhook request.',
            ], 401);
        }

        $phone = $this->whatsAppCloudApiService->normalizePhone((string) ($statusNode['recipient_id'] ?? ''));

        if ($phone === '') {
            return response()->json([
                'success' => true,
                'ignored' => true,
                'reason' => 'missing_phone',
            ]);
        }

        $message = $this->messageService->syncOutboundStatusFromWebhook($instance, [
            'data' => [
                'key' => [
                    'id' => $statusNode['id'] ?? null,
                ],
                'status' => $this->normalizeStatus((string) ($statusNode['status'] ?? '')),
                'messageId' => $statusNode['id'] ?? null,
            ],
        ], $phone);

        return response()->json([
            'success' => true,
            'updated' => (bool) $message,
            'message_id' => $message?->id,
        ]);
    }

    private function hasStatuses(array $payload): bool
    {
        return is_array($payload['entry'][0]['changes'][0]['value']['statuses'][0] ?? null);
    }

    private function findInstanceByVerifyToken(string $token): ?WhatsappInstance
    {
        return WhatsappInstance::query()
            ->where('provider', 'whatsapp_cloud_api')
            ->get()
            ->first(fn (WhatsappInstance $instance) => hash_equals((string) $instance->cloudApiVerifyToken(), $token));
    }

    private function findInstanceByPhoneNumberId(string $phoneNumberId, bool $onlyActive): ?WhatsappInstance
    {
        if ($phoneNumberId === '') {
            return null;
        }

        $query = WhatsappInstance::query()
            ->where('provider', 'whatsapp_cloud_api');

        if ($onlyActive) {
            $query->where('is_active', true);
        }

        return $query->get()
            ->first(fn (WhatsappInstance $instance) => $instance->cloudApiPhoneNumberId() === $phoneNumberId);
    }

    private function isAuthorizedSignature(Request $request, WhatsappInstance $instance): bool
    {
        $appSecret = $instance->cloudApiAppSecret();

        if ($appSecret === null) {
            return true;
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if (! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $appSecret);

        return hash_equals($expected, $signature);
    }

    private function normalizeStatus(string $status): string
    {
        return match (strtolower($status)) {
            'read' => 'READ',
            'delivered' => 'DELIVERY_ACK',
            default => strtoupper($status),
        };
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
                Log::warning('Failed to capture inbound attachment from Cloud API.', [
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
