<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Messaging\ConversationHandoffService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ConversationService
{
    public function __construct(
        private readonly ConversationHandoffService $conversationHandoff,
        private readonly AutomationSettingsService $automationSettings,
    ) {}

    public function findOrCreateForIncomingMessage(
        Contact $contact,
        WhatsappInstance $instance,
        array $messageData
    ): Conversation {
        if ((int) $contact->organization_id !== (int) $instance->organization_id) {
            throw new RuntimeException('The contact does not belong to the channel organization.');
        }

        return DB::transaction(function () use ($contact, $instance, $messageData): Conversation {
            // Serialize on an existing tenant-owned row, including when there is
            // no conversation yet. The enclosing webhook keeps this lock until
            // its inbound message and event have committed.
            $lockedContact = Contact::query()
                ->where('organization_id', $instance->organization_id)
                ->whereKey($contact->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $this->resolveIncomingConversation($lockedContact, $instance, $messageData);
        });
    }

    private function resolveIncomingConversation(
        Contact $contact,
        WhatsappInstance $instance,
        array $messageData
    ): Conversation {
        $openConversations = Conversation::query()
            ->with('whatsappInstance')
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->whereIn('status', ['waiting', 'open', 'pending_contact', 'pending_agent', 'transferred'])
            ->latest('last_message_at')
            ->latest('id')
            // Current reads are required: ContactService may already have
            // established an older REPEATABLE READ snapshot before the lock.
            ->lockForUpdate()
            ->get();
        $openConversations = $openConversations
            ->filter(fn (Conversation $conversation) => $conversation->usesSameChannelAs($instance))
            ->values();

        $shortcutCommand = $this->normalizeShortcutCommand((string) ($messageData['body'] ?? ''));

        if ($shortcutCommand !== null) {
            $activeInternalFlow = $openConversations->first(fn (Conversation $conversation) => $this->isAwaitingInternalFlow($conversation));

            if ($activeInternalFlow) {
                return $this->syncConversationInstance($activeInternalFlow, $instance);
            }

            return $this->createIncomingConversation($contact, $instance, $messageData);
        }

        $activeInternalFlow = $openConversations->first(fn (Conversation $conversation) => $this->isAwaitingInternalFlow($conversation));

        if ($activeInternalFlow) {
            return $this->syncConversationInstance($activeInternalFlow, $instance);
        }

        $externalConversation = $openConversations->first(fn (Conversation $conversation) => $this->isExternalConversation($conversation));

        if ($externalConversation) {
            return $this->syncConversationInstance($externalConversation, $instance);
        }

        $recentClosedConversation = Conversation::query()
            ->with('whatsappInstance')
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->where('status', 'closed')
            ->where('closed_at', '>=', now()->subHours(24))
            ->latest('closed_at')
            ->latest('id')
            ->lockForUpdate()
            ->get()
            ->first(fn (Conversation $conversation) => $conversation->usesSameChannelAs($instance));

        if ($recentClosedConversation) {
            $defaultDepartment = $this->getDefaultDepartment($instance->organization);
            $previousDepartmentId = $recentClosedConversation->current_department_id;
            $previousEventId = (int) DomainEvent::query()
                ->where('organization_id', $instance->organization_id)
                ->where('conversation_id', $recentClosedConversation->id)
                ->max('id');
            $baseMetadata = $this->sanitizeMetadataForExternalReopen($recentClosedConversation->metadata ?? []);
            $baseMetadata = $this->resumeAutomationMetadata($baseMetadata, 'inbound_reopen');
            $metadata = array_merge(
                $baseMetadata,
                // A reopened inbound cycle gets its own initial identity too:
                // concurrent inbounds must not become two initial prompts in OFF.
                DepartmentSelectionService::initialReceptionMetadata(),
                $this->channelMetadata($instance),
                [
                    'service_audience' => 'external',
                    'reopened_after_close_at' => now()->toISOString(),
                    'previous_closed_department_id' => $previousDepartmentId,
                    'reopen_domain_event_floor_id' => $previousEventId,
                ]
            );

            $recentClosedConversation->forceFill([
                'whatsapp_instance_id' => $instance->id,
                'current_department_id' => $defaultDepartment->id,
                'status' => 'waiting',
                'assigned_user_id' => null,
                'assigned_at' => null,
                'closed_by' => null,
                'closed_at' => null,
                'requires_human' => false,
                'bot_enabled' => true,
                'metadata' => $metadata,
            ])->save();

            $reopenEvent = $recentClosedConversation->events()->create([
                'organization_id' => $instance->organization_id,
                'department_id' => $defaultDepartment->id,
                'event_type' => 'conversation.reopened',
                'description' => 'Conversa reaberta automaticamente por nova mensagem recebida em ate 24 horas.',
                'from_department_id' => $previousDepartmentId,
                'to_department_id' => $defaultDepartment->id,
                'metadata' => [
                    'source' => 'webhook',
                    'previous_department_id' => $previousDepartmentId,
                    'reopened_department_id' => $defaultDepartment->id,
                ],
            ]);
            $this->conversationHandoff->recordAutomationResumed(
                $recentClosedConversation,
                'inbound_reopen',
                $reopenEvent,
            );

            return $recentClosedConversation;
        }

        return $this->createIncomingConversation($contact, $instance, $messageData);
    }

    public function registerMessageReceived(Conversation $conversation, ConversationMessage $message): void
    {
        $conversation->forceFill([
            'last_message' => $message->body,
            'last_message_at' => $message->received_at ?? $message->created_at,
            'unread_count' => $conversation->unread_count + 1,
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $message->department_id ?? $conversation->current_department_id,
            'event_type' => 'message.received',
            'description' => 'Mensagem recebida pelo WhatsApp.',
            'metadata' => [
                'message_id' => $message->id,
                'external_message_id' => $message->external_message_id,
            ],
        ]);
    }

    /**
     * @param  array<int, int>  $visibleDepartmentIds
     */
    public function findOrCreateForOutgoingMessage(
        Contact $contact,
        WhatsappInstance $instance,
        Department $department,
        ?User $user = null,
        array $visibleDepartmentIds = []
    ): Conversation {
        $openConversation = Conversation::query()
            ->with('whatsappInstance')
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->whereIn('status', ['waiting', 'open', 'pending_contact', 'pending_agent', 'transferred'])
            ->when(
                $user,
                fn ($query) => $query->where(function ($visibilityQuery) use ($user, $visibleDepartmentIds) {
                    $visibilityQuery->where('assigned_user_id', $user->id)
                        ->orWhere('requester_user_id', $user->id)
                        ->orWhereIn('current_department_id', $visibleDepartmentIds !== [] ? $visibleDepartmentIds : [-1]);
                })
            )
            ->latest('last_message_at')
            ->latest('id')
            ->get()
            ->first(fn (Conversation $conversation) => $conversation->usesSameChannelAs($instance));

        if ($openConversation) {
            return $this->syncConversationInstance($openConversation, $instance);
        }

        $recentClosedConversation = Conversation::query()
            ->with('whatsappInstance')
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->where('status', 'closed')
            ->where('closed_at', '>=', now()->subHours(24))
            ->when(
                $user,
                fn ($query) => $query->where(function ($visibilityQuery) use ($user, $visibleDepartmentIds) {
                    $visibilityQuery->where('assigned_user_id', $user->id)
                        ->orWhere('requester_user_id', $user->id)
                        ->orWhereIn('current_department_id', $visibleDepartmentIds !== [] ? $visibleDepartmentIds : [-1]);
                })
            )
            ->latest('closed_at')
            ->latest('id')
            ->get()
            ->first(fn (Conversation $conversation) => $conversation->usesSameChannelAs($instance));

        if ($recentClosedConversation) {
            $previousDepartmentId = $recentClosedConversation->current_department_id;
            $baseMetadata = $this->sanitizeMetadataForExternalReopen($recentClosedConversation->metadata ?? []);
            $baseMetadata = $this->resumeAutomationMetadata($baseMetadata, 'panel_outbound_reopen');

            $recentClosedConversation->forceFill([
                'whatsapp_instance_id' => $instance->id,
                'current_department_id' => $department->id,
                'status' => 'waiting',
                'assigned_user_id' => null,
                'assigned_at' => null,
                'closed_by' => null,
                'closed_at' => null,
                'requires_human' => false,
                'bot_enabled' => true,
                'metadata' => array_merge($baseMetadata, $this->channelMetadata($instance), [
                    'reopened_after_outbound_at' => now()->toISOString(),
                    'previous_closed_department_id' => $previousDepartmentId,
                ]),
            ])->save();

            $reopenEvent = $recentClosedConversation->events()->create([
                'organization_id' => $instance->organization_id,
                'department_id' => $department->id,
                'user_id' => $user?->id,
                'event_type' => 'conversation.reopened',
                'description' => 'Conversa reaberta para novo contato ativo pelo painel.',
                'from_department_id' => $previousDepartmentId,
                'to_department_id' => $department->id,
                'metadata' => [
                    'source' => 'panel_outbound',
                    'previous_department_id' => $previousDepartmentId,
                    'reopened_department_id' => $department->id,
                ],
            ]);
            $this->conversationHandoff->recordAutomationResumed(
                $recentClosedConversation,
                'panel_outbound_reopen',
                $reopenEvent,
            );

            return $recentClosedConversation;
        }

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => null,
            'last_message_at' => null,
            'unread_count' => 0,
            'metadata' => $this->channelMetadata($instance),
        ]);

        $conversation->events()->create([
            'organization_id' => $instance->organization_id,
            'department_id' => $department->id,
            'user_id' => $user?->id,
            'event_type' => 'conversation.created',
            'description' => 'Conversa iniciada ativamente pelo painel.',
            'to_department_id' => $department->id,
            'metadata' => [
                'source' => 'panel_outbound',
            ],
        ]);

        return $conversation;
    }

    public function getDefaultDepartment(Organization $organization): Department
    {
        $department = Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_default', true)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        $department ??= Department::query()
            ->where('organization_id', $organization->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        if (! $department) {
            throw new RuntimeException('No active department found for organization.');
        }

        return $department;
    }

    private function createIncomingConversation(
        Contact $contact,
        WhatsappInstance $instance,
        array $messageData
    ): Conversation {
        if ((int) $contact->organization_id !== (int) $instance->organization_id) {
            throw new RuntimeException('The contact does not belong to the channel organization.');
        }

        $department = $this->getDefaultDepartment($instance->organization);
        $metadata = $this->channelMetadata($instance);
        $organization = $instance->organization;
        $settings = $this->automationSettings->resolve($instance);
        // Do not interpose department reception on the existing commercial
        // entry points, external engines or explicit internal shortcuts.
        if ($instance->is_active && $organization->hasFeature('conversations')
            && ($organization->settings['automation_engine'] ?? 'internal') === 'internal'
            && $this->normalizeShortcutCommand((string) ($messageData['body'] ?? '')) === null
            && ! $department->payment_enabled && ! $department->event_table_sales_enabled
            && ! $settings['keyword_routing_enabled']
            && $settings['reopen_department_menu_enabled']
            && $organization->departments()->where('is_active', true)->where('is_public_entry', true)->exists()) {
            $metadata = array_merge($metadata, DepartmentSelectionService::initialReceptionMetadata());
        }

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => $messageData['body'],
            'last_message_at' => $messageData['received_at'],
            'unread_count' => 0,
            'metadata' => $metadata,
        ]);

        $conversation->events()->create([
            'organization_id' => $instance->organization_id,
            'department_id' => $department->id,
            'event_type' => 'conversation.created',
            'description' => 'Conversa criada automaticamente a partir de mensagem recebida pelo WhatsApp.',
            'to_department_id' => $department->id,
            'metadata' => [
                'source' => 'webhook',
            ],
        ]);

        return $conversation;
    }

    private function isAwaitingInternalFlow(Conversation $conversation): bool
    {
        $metadata = $conversation->metadata ?? [];

        return (bool) ($metadata['awaiting_internal_registration'] ?? false)
            || (bool) ($metadata['awaiting_internal_menu_choice'] ?? false)
            || (bool) ($metadata['awaiting_internal_department_selection'] ?? false)
            || (bool) ($metadata['awaiting_internal_ticket_department_selection'] ?? false)
            || (bool) ($metadata['awaiting_internal_ticket_intake'] ?? false);
    }

    private function isExternalConversation(Conversation $conversation): bool
    {
        $metadata = $conversation->metadata ?? [];
        $internalRequestType = (string) ($metadata['internal_request_type'] ?? '');

        if (in_array($internalRequestType, ['request', 'ticket'], true)) {
            return false;
        }

        if ($this->isAwaitingInternalFlow($conversation)) {
            return false;
        }

        return ($metadata['service_audience'] ?? 'external') !== 'internal';
    }

    private function normalizeShortcutCommand(string $body): ?string
    {
        $normalized = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $body) ?? $body;
        $normalized = mb_strtolower(trim($normalized));
        $normalized = preg_replace('/^[\/\\\\\s]+/', '', $normalized) ?? $normalized;

        return in_array($normalized, ['etec', 'interno', 'professor', 'atalho'], true)
            ? $normalized
            : null;
    }

    private function sanitizeMetadataForExternalReopen(array $metadata): array
    {
        unset(
            $metadata['department_selection_reception_cycle'],
            $metadata['awaiting_internal_registration'],
            $metadata['awaiting_internal_menu_choice'],
            $metadata['awaiting_internal_department_selection'],
            $metadata['awaiting_internal_ticket_department_selection'],
            $metadata['awaiting_internal_ticket_intake'],
            $metadata['internal_ticket_intake_step'],
            $metadata['internal_ticket_department_id'],
            $metadata['internal_shortcut_triggered_at'],
            $metadata['internal_request_type'],
            $metadata['internal_ticket_summary'],
            $metadata['internal_ticket_location'],
            $metadata['internal_ticket_details'],
            $metadata['internal_ticket_equipment'],
            $metadata['internal_ticket_opened_at'],
            $metadata['internal_ticket_opened_via'],
            $metadata['awaiting_sales_menu_choice'],
            $metadata['sales_menu_prompted_at'],
            $metadata['sales_menu_handoff_to_human'],
            $metadata['payment_flow_active'],
            $metadata['payment_flow_step'],
            $metadata['payment_flow_started_by_user_id'],
            $metadata['payment_flow_started_at'],
            $metadata['payment_flow_department_id'],
            $metadata['payment_flow_data']
        );

        return $metadata;
    }

    /**
     * A reopened conversation starts a new automation generation. Preserve
     * durable customer/appointment references, but never carry a human
     * handoff or a stale offer into the new lifecycle.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function resumeAutomationMetadata(array $metadata, string $reason): array
    {
        $guided = (array) ($metadata['guided_scheduling'] ?? []);
        if ($guided !== []) {
            $metadata['guided_scheduling'] = array_filter([
                'stage' => 'idle',
                'version' => (int) ($guided['version'] ?? 0) + 1,
                'generation' => (int) ($guided['generation'] ?? 0) + 1,
                'last_message_id' => $guided['last_message_id'] ?? null,
                'appointment_id' => $guided['appointment_id'] ?? null,
                'handoff' => false,
                'resumed_at' => now()->toISOString(),
                'resume_reason' => $reason,
            ], fn ($value) => $value !== null);
        }

        $services = (array) ($metadata['services_context'] ?? []);
        if ($services !== []) {
            $metadata['services_context'] = array_filter([
                'schema_version' => (int) ($services['schema_version'] ?? 1),
                'version' => (int) ($services['version'] ?? 0) + 1,
                'generation' => (int) ($services['generation'] ?? 0) + 1,
                'workflow_id' => $services['workflow_id'] ?? null,
                'workflow_version' => $services['workflow_version'] ?? null,
                'instance_id' => $services['instance_id'] ?? null,
                'integration_application_id' => $services['integration_application_id'] ?? null,
                'customer' => $services['customer'] ?? null,
                'appointment' => $services['appointment'] ?? null,
                'stage' => 'home',
                'handoff' => false,
                'resumed_at' => now()->toISOString(),
                'resume_reason' => $reason,
                'expires_at' => now()->addMinutes(30)->toISOString(),
            ], fn ($value) => $value !== null);
        }

        return $metadata;
    }

    private function syncConversationInstance(Conversation $conversation, WhatsappInstance $instance): Conversation
    {
        $conversation->syncWhatsappChannel($instance);

        // syncWhatsappChannel updates this model in place. A plain refresh
        // could return to the webhook's pre-lock snapshot under MySQL RR.
        return $conversation->setRelation('whatsappInstance', $instance);
    }

    /**
     * @return array<string, mixed>
     */
    private function channelMetadata(WhatsappInstance $instance): array
    {
        return array_filter([
            'channel_phone_number' => $instance->phone_number,
            'channel_provider' => $instance->provider,
        ], fn ($value) => $value !== null && $value !== '');
    }
}
