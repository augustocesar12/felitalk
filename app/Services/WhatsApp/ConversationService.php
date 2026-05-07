<?php

namespace App\Services\WhatsApp;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use RuntimeException;

class ConversationService
{
    public function findOrCreateForIncomingMessage(
        Contact $contact,
        WhatsappInstance $instance,
        array $messageData
    ): Conversation {
        $openConversation = Conversation::query()
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->whereIn('status', ['waiting', 'open', 'pending_contact', 'pending_agent', 'transferred'])
            ->latest('last_message_at')
            ->latest('id')
            ->first();

        if ($openConversation) {
            return $openConversation;
        }

        $recentClosedConversation = Conversation::query()
            ->where('organization_id', $instance->organization_id)
            ->where('contact_id', $contact->id)
            ->where('status', 'closed')
            ->where('closed_at', '>=', now()->subHours(24))
            ->latest('closed_at')
            ->latest('id')
            ->first();

        if ($recentClosedConversation) {
            $defaultDepartment = $this->getDefaultDepartment($instance->organization);
            $previousDepartmentId = $recentClosedConversation->current_department_id;
            $metadata = array_merge(
                $recentClosedConversation->metadata ?? [],
                DepartmentSelectionService::awaitingMetadata(),
                [
                    'reopened_after_close_at' => now()->toISOString(),
                    'previous_closed_department_id' => $previousDepartmentId,
                ]
            );

            $recentClosedConversation->forceFill([
                'current_department_id' => $defaultDepartment->id,
                'status' => 'waiting',
                'assigned_user_id' => null,
                'assigned_at' => null,
                'closed_by' => null,
                'closed_at' => null,
                'metadata' => $metadata,
            ])->save();

            $recentClosedConversation->events()->create([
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

            return $recentClosedConversation;
        }

        $department = $this->getDefaultDepartment($instance->organization);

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
}
