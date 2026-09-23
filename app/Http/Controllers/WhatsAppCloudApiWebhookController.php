<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MetaEmbeddedSignupSetting;
use App\Models\WhatsappInstance;
use App\Services\Events\EventSalesFlowService;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\MessagingAccessPolicy;
use App\Services\Messaging\MessagingProviderRegistry;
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
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

class WhatsAppCloudApiWebhookController extends Controller
{
    public function __construct(
        private readonly WhatsAppCloudApiService $whatsAppCloudApiService,
        private readonly MessagingProviderRegistry $messagingProviders,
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
        private readonly MessagingAccessPolicy $messagingAccess,
    ) {}

    public function verify(Request $request)
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($mode !== 'subscribe' || $token === '') {
            return response('Invalid verification request.', 403);
        }

        $platform = MetaEmbeddedSignupSetting::active();
        $platformTokenMatches = $platform?->isReady()
            && hash_equals((string) $platform->verify_token, $token);
        $instance = $platformTokenMatches ? null : $this->findInstanceByVerifyToken($token);

        if (! $platformTokenMatches && ! $instance) {
            return response('Verification token not found.', 403);
        }

        return response($challenge, 200);
    }

    public function handle(Request $request): JsonResponse
    {
        // Reject obviously unauthenticated requests before JSON decoding. Resolving
        // an instance-specific secret still requires the phone number in the body.
        if (! preg_match('/^sha256=[a-fA-F0-9]{64}$/', (string) $request->header('X-Hub-Signature-256', ''))) {
            Log::notice('Meta webhook authentication failed.', ['reason' => 'missing_or_malformed_signature']);
            return response()->json(['success' => false, 'message' => 'Unauthorized webhook request.'], 401);
        }
        try {
            $payload = $request->all();
            $items = [];
            foreach (($payload['entry'] ?? []) as $entry) {
                foreach (($entry['changes'] ?? []) as $change) {
                    $value = $change['value'] ?? [];
                    if (! is_array($value)) continue;
                    $phoneId = (string) ($value['metadata']['phone_number_id'] ?? '');
                    foreach (['messages', 'statuses'] as $kind) {
                        foreach (($value[$kind] ?? []) as $node) {
                            if (is_array($node)) $items[] = compact('value', 'phoneId', 'kind', 'node');
                        }
                    }
                }
            }
            if ($items === []) {
                // Unsupported Meta changes are still authenticated before ACK.
                $authenticated = false;
                foreach (($payload['entry'] ?? []) as $entry) {
                    foreach (($entry['changes'] ?? []) as $change) {
                        $phoneId = (string) ($change['value']['metadata']['phone_number_id'] ?? '');
                        $wabaId = (string) ($entry['id'] ?? '');
                        $instance = $phoneId !== ''
                            ? $this->findInstanceByPhoneNumberId($phoneId, true)
                            : $this->findInstanceByBusinessAccountId($wabaId);
                        if (! $instance || ! $this->isAuthorizedSignature($request, $instance)) {
                            return response()->json(['success' => false, 'message' => 'Unauthorized webhook request.'], 401);
                        }
                        $authenticated = true;
                    }
                }
                return $authenticated
                    ? response()->json(['success' => true, 'ignored' => true, 'reason' => 'unsupported_event'])
                    : response()->json(['success' => false, 'message' => 'Unauthorized webhook request.'], 401);
            }

            // Authenticate every channel in the batch before performing any domain write.
            foreach ($items as $index => $item) {
                $instance = $this->findInstanceByPhoneNumberId($item['phoneId'], true);
                if (! $instance) {
                    Log::warning('Meta webhook channel not found.', ['phone_number_id_suffix' => substr($item['phoneId'], -4)]);
                    return response()->json(['success' => false, 'message' => 'WhatsApp instance not found.'], 404);
                }
                if (! $this->isAuthorizedSignature($request, $instance)) {
                    return response()->json(['success' => false, 'message' => 'Unauthorized webhook request.'], 401);
                }
                $items[$index]['instance'] = $instance;
            }

            $results = [];
            foreach ($items as $item) {
                $instance = $item['instance'];
                if (! $this->messagingAccess->allows($instance)) {
                    Log::notice('Meta webhook ignored for unauthorized tenant.', ['organization_id' => $instance->organization_id, 'instance_id' => $instance->id]);
                    $results[] = ['success' => true, 'ignored' => true, 'reason' => 'entitlement_denied'];
                    continue;
                }
                $single = ['entry' => [['changes' => [['value' => array_merge($item['value'], [
                    'messages' => $item['kind'] === 'messages' ? [$item['node']] : [],
                    'statuses' => $item['kind'] === 'statuses' ? [$item['node']] : [],
                ])]]]]];
                $results[] = $item['kind'] === 'statuses'
                    ? $this->handleStatusWebhook($single, $request)->getData(true)
                    : $this->handleInboundMessage($single, $instance);
            }

            return response()->json(count($results) === 1 ? $results[0] : ['success' => true, 'results' => $results]);
        } catch (Throwable $exception) {
            Log::error('Failed to process WhatsApp Cloud API webhook.', [
                'exception' => $exception::class,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to process webhook.',
            ], 500);
        }
    }

    private function handleInboundMessage(array $payload, WhatsappInstance $instance): array
    {
        $inbound = $this->messagingProviders->get('whatsapp_cloud_api')->parseInbound($payload);
        if (! $this->messagingProviders->get('whatsapp_cloud_api')->shouldProcessInbound($inbound)) {
            return ['success' => true, 'ignored' => true, 'reason' => 'unsupported_event'];
        }
        $data = $inbound->toLegacyArray();
        if ($this->messageService->isDuplicate($instance->organization_id, $data['external_message_id'], $instance->id)) {
            return ['success' => true, 'duplicate' => true];
        }
        try {
            $result = DB::transaction(function () use ($instance, $data) {
                $contact = $this->contactService->findOrCreateFromWhatsapp($instance->organization, $data);
                $conversation = $this->conversationService->findOrCreateForIncomingMessage($contact, $instance, $data);
                $message = $this->messageService->createInboundMessage($conversation, $data);
                $this->conversationService->registerMessageReceived($conversation, $message);
                app(DomainEventBus::class)->record($instance->organization_id, $conversation->id,
                    'message.received', ['message_id' => $message->id, 'message_data' => $data], 'received:'.$message->id);
                return compact('contact', 'conversation', 'message');
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->messageService->isDuplicate($instance->organization_id, $data['external_message_id'], $instance->id)) {
                return ['success' => true, 'duplicate' => true];
            }
            throw $exception;
        }
        return ['success' => true, 'contact_id' => $result['contact']->id,
            'conversation_id' => $result['conversation']->id, 'message_id' => $result['message']->id];
    }

    private function handleStatusWebhook(array $payload, Request $request): JsonResponse
    {
        $statusNode = $payload['entry'][0]['changes'][0]['value']['statuses'][0] ?? [];
        $phoneNumberId = (string) ($payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] ?? '');
        $instance = $this->findInstanceByPhoneNumberId($phoneNumberId, true);

        if (! $instance) {
            Log::warning('WhatsApp Cloud API status webhook received for unknown phone number ID.', [
                'phone_number_id_suffix' => substr($phoneNumberId, -4),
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

    private function findInstanceByBusinessAccountId(string $wabaId): ?WhatsappInstance
    {
        if ($wabaId === '') {
            return null;
        }

        return WhatsappInstance::query()
            ->where('provider', 'whatsapp_cloud_api')
            ->where('is_active', true)
            ->get()
            ->first(fn (WhatsappInstance $instance) => $instance->cloudApiBusinessAccountId() === $wabaId);
    }

    private function isAuthorizedSignature(Request $request, WhatsappInstance $instance): bool
    {
        $appSecret = MetaEmbeddedSignupSetting::active()?->app_secret ?: $instance->cloudApiAppSecret();

        if (! is_string($appSecret) || trim($appSecret) === '') {
            Log::error('Meta webhook signature verification is not configured.', [
                'instance_id' => $instance->id, 'organization_id' => $instance->organization_id,
            ]);
            return false;
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if (! str_starts_with($signature, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $appSecret);

        $authorized = hash_equals($expected, $signature);
        if (! $authorized) {
            Log::notice('Meta webhook authentication failed.', [
                'reason' => 'invalid_signature', 'organization_id' => $instance->organization_id,
                'instance_id' => $instance->id,
            ]);
        }
        return $authorized;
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
