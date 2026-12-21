<?php

namespace App\Http\Controllers;

use App\Jobs\SyncEvolutionExternalMessage;
use App\Models\Conversation;
use App\Models\WhatsappInstance;
use App\Services\Customers\ConversationCompanyResolver;
use App\Services\DigitalSales\DigitalBuyerOtp;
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
use App\Services\WhatsApp\EvolutionGoConnectionStateService;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\ExternalWhatsAppMessageService;
use App\Services\WhatsApp\InternalServiceFlowService;
use App\Services\WhatsApp\KeywordRoutingService;
use App\Services\WhatsApp\MessageService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Throwable;

class EvolutionGoWebhookController extends Controller
{
    public function __construct(
        private readonly EvolutionGoService $evolutionGoService,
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

    public function handle(Request $request): JsonResponse
    {
        $authorization = $this->authorizeWebhook($request);

        if ($authorization !== true) {
            return $authorization;
        }

        $routeInstance = $this->routeWhatsappInstance($request);
        if ($routeInstance && ! $routeInstance->is_active) {
            return response()->json(['success' => true, 'ignored' => true, 'reason' => 'instance_inactive']);
        }

        try {
            $payload = $request->all();
            $eventName = $this->normalizeWebhookEventName(
                (string) ($payload['event'] ?? $payload['data']['event'] ?? '')
            );

            if (in_array($eventName, ['connected', 'disconnected', 'pairsuccess', 'offlinesynccompleted', 'loggedout', 'qrtimeout', 'qrcode', 'qrsuccess'], true)) {
                return $this->handleNativeGoLifecycleEvent($request, $payload, $eventName);
            }

            // Attendance never accepts groups, including status updates. The assistant
            // uses its own authenticated webhook and group allowlist.
            if ($this->evolutionGoService->isGroupPayload($payload)) {
                return response()->json(['success' => true, 'ignored' => true, 'reason' => 'group']);
            }

            if (in_array($eventName, ['messagesupdate', 'messageupdate'], true)) {
                return $this->handleMessageStatusWebhook($payload);
            }

            if ($eventName !== '' && ! $this->isIncomingMessageEvent($eventName)) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'unsupported_event',
                ]);
            }

            try {
                $inboundMessage = $this->messagingProviders->get('evolution_go')->parseInbound($payload);
                $messageData = $inboundMessage->toLegacyArray();
            } catch (InvalidArgumentException $exception) {
                Log::warning('Evolution Go webhook ignored because message metadata is incomplete.', [
                    'event' => $payload['event'] ?? $payload['data']['event'] ?? null,
                    'reason' => $exception->getMessage(),
                    'payload_keys' => array_keys($payload),
                    'data_keys' => is_array($payload['data'] ?? null) ? array_keys($payload['data']) : [],
                ]);

                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'missing_phone',
                ]);
            }

            if (empty($messageData['instance_key']) && empty($messageData['instance_name'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Webhook payload does not include an instance identifier.',
                ], 422);
            }

            if (($messageData['is_channel'] ?? false) || ($messageData['is_broadcast'] ?? false)) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => ($messageData['is_channel'] ?? false) ? 'channel' : 'broadcast',
                ]);
            }

            if (! $this->messagingProviders->get('evolution_go')->shouldProcessInbound($inboundMessage)) {
                return response()->json([
                    'success' => true,
                    'ignored' => true,
                    'reason' => 'unsupported_event',
                ]);
            }

            $instance = $this->routeWhatsappInstance($request) ?? $this->findWhatsappInstance($messageData);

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

            if (! $this->messagingAccess->allows($instance)) {
                Log::notice('Evolution webhook ignored for unauthorized tenant.', [
                    'organization_id' => $instance->organization_id, 'instance_id' => $instance->id,
                ]);

                return response()->json(['success' => true, 'ignored' => true, 'reason' => 'entitlement_denied']);
            }

            if ($this->messageService->isDuplicate($instance->organization_id, $messageData['external_message_id'], $instance->id)) {
                return response()->json([
                    'success' => true,
                    'duplicate' => true,
                ]);
            }

            if ($messageData['is_group']) {
                return response()->json(['success' => true, 'ignored' => true, 'reason' => 'group']);
            }

            if ($messageData['from_me']) {
                if (app(DigitalBuyerOtp::class)->matchesEcho($instance, $messageData)) {
                    return response()->json(['success' => true, 'ignored' => true]);
                }

                if (app(ExternalWhatsAppMessageService::class)->sync($instance, $messageData)) {
                    return response()->json(['success' => true, 'external_outbound' => true]);
                }

                // An in-flight FeliTalk send may not have persisted its provider ID yet.
                SyncEvolutionExternalMessage::dispatch((int) $instance->organization_id, (int) $instance->id, $messageData)
                    ->delay(now()->addSeconds(15))->afterCommit();

                return response()->json(['success' => true, 'queued' => true]);
            }

            try {
                $result = DB::transaction(function () use ($instance, $messageData) {
                    $contact = $this->contactService->findOrCreateFromWhatsapp($instance->organization, $messageData);
                    $conversation = $this->conversationService->findOrCreateForIncomingMessage($contact, $instance, $messageData);
                    $message = $this->messageService->createInboundMessage($conversation, $messageData);

                    $this->conversationService->registerMessageReceived($conversation, $message);
                    app(ConversationCompanyResolver::class)
                        ->resolve($conversation, $message->body);

                    app(DomainEventBus::class)->record($instance->organization_id, $conversation->id,
                        'message.received', ['message_id' => $message->id, 'message_data' => $messageData], 'received:'.$message->id);

                    return compact('contact', 'conversation', 'message');
                }, attempts: 3);
            } catch (UniqueConstraintViolationException $exception) {
                if ($this->messageService->isDuplicate($instance->organization_id, $messageData['external_message_id'], $instance->id)) {
                    return response()->json(['success' => true, 'duplicate' => true]);
                }
                throw $exception;
            }

            $this->attachmentService->queueInboundCapture($result['message']);

            return response()->json([
                'success' => true,
                'contact_id' => $result['contact']->id,
                'conversation_id' => $result['conversation']->id,
                'message_id' => $result['message']->id,
            ]);
        } catch (Throwable $exception) {
            Log::error('Failed to process Evolution Go webhook.', [
                'message' => $exception instanceof PDOException
                    ? 'Database query failed while processing webhook.'
                    : Str::limit($exception->getMessage(), 500),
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

        if (! $this->messagingAccess->allows($instance)) {
            return response()->json(['success' => true, 'ignored' => true, 'reason' => 'entitlement_denied']);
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

    private function handleNativeGoLifecycleEvent(Request $request, array $payload, string $eventName): JsonResponse
    {
        $instance = $this->routeWhatsappInstance($request) ?? $this->findWhatsappInstance([
            'instance_key' => $payload['instanceId'] ?? null,
            'instance_name' => null,
        ]);

        if (! $instance) {
            return response()->json(['success' => false, 'message' => 'WhatsApp instance not found.'], 404);
        }

        if (in_array($eventName, ['connected', 'offlinesynccompleted', 'qrsuccess', 'pairsuccess', 'disconnected', 'loggedout', 'qrtimeout'], true)) {
            try {
                $providerConnected = app(EvolutionGoProvisioningService::class)->getConnectionStatus($instance)->connected;
            } catch (Throwable $exception) {
                Log::warning('Evolution Go lifecycle status could not be verified.', [
                    'whatsapp_instance_id' => $instance->id, 'event' => $eventName,
                    'exception' => $exception::class,
                ]);

                return response()->json(['success' => true, 'status' => $instance->status, 'verification_pending' => true]);
            }
        }

        if ($providerConnected ?? false) {
            app(EvolutionGoConnectionStateService::class)->markConnected($instance);
        } elseif (in_array($eventName, ['disconnected', 'loggedout'], true)) {
            $instance->forceFill(['status' => 'disconnected'])->save();
        } elseif (in_array($eventName, ['connected', 'offlinesynccompleted', 'qrsuccess', 'pairsuccess'], true)) {
            $instance->forceFill(['status' => 'awaiting_pairing'])->save();
        } elseif ($eventName === 'qrtimeout' && $instance->status !== 'connected') {
            $instance->forceFill(['status' => 'expired'])->save();
        }

        return response()->json(['success' => true, 'status' => $instance->fresh()->status]);
    }

    private function normalizeWebhookEventName(string $eventName): string
    {
        return str_replace(['.', '_', '-', ' '], '', Str::lower(trim($eventName)));
    }

    private function isIncomingMessageEvent(string $eventName): bool
    {
        return in_array($eventName, [
            'message',
            'messageupsert',
            'messagesupsert',
            'buttonclick',
        ], true);
    }

    private function authorizeWebhook(Request $request): JsonResponse|bool
    {
        $routeInstance = $this->routeWhatsappInstance($request);
        $routeSecret = (string) ($request->route('secret') ?? '');
        $storedRouteSecret = (string) (($routeInstance?->settings ?? [])['onboarding_webhook_secret'] ?? '');

        if ($storedRouteSecret !== '') {
            try {
                $storedRouteSecret = Crypt::decryptString($storedRouteSecret);
            } catch (Throwable) {
                // Compatibilidade com instancias criadas antes da criptografia deste campo.
            }
        }

        if (
            $routeInstance
            && $routeInstance->is_active
            && $routeSecret !== ''
            && $storedRouteSecret !== ''
            && hash_equals($storedRouteSecret, $routeSecret)
        ) {
            return true;
        }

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
        $payloadApiKey = $request->input('apikey')
            ?? $request->input('api_key')
            ?? $request->input('instanceToken')
            ?? $request->input('instance_token');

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
                    $query->orWhere('instance_key', $messageData['instance_key'])
                        ->orWhere('remote_instance_id', $messageData['instance_key']);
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
        return $this->routeWhatsappInstance($request) ?? $this->findWhatsappInstanceFromArray($request->all());
    }

    private function routeWhatsappInstance(Request $request): ?WhatsappInstance
    {
        $routeValue = $request->route('instance');

        if ($routeValue instanceof WhatsappInstance) {
            return $routeValue;
        }

        if (is_numeric($routeValue)) {
            return WhatsappInstance::query()->find((int) $routeValue);
        }

        return null;
    }

    private function findWhatsappInstanceFromArray(array $payload): ?WhatsappInstance
    {
        $data = $payload['data'] ?? [];

        return $this->findWhatsappInstance([
            'instance_key' => $payload['instance']
                ?? $payload['instanceKey']
                ?? $payload['instance_key']
                ?? $payload['instanceId']
                ?? $data['instance']
                ?? $data['instanceKey']
                ?? $data['instanceId']
                ?? null,
            'instance_name' => $payload['instanceName']
                ?? $payload['instance_name']
                ?? $payload['name']
                ?? $data['instanceName']
                ?? $data['instance_name']
                ?? null,
        ]);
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
