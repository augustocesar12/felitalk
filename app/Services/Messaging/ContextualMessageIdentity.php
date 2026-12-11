<?php

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventSector;
use App\Services\WhatsApp\AutomationSettingsService;

/** Identity of existing menu/greeting producers, not a conversation state machine. */
final class ContextualMessageIdentity
{
    public function capture(Conversation $conversation, OutboundMessageSource $source, array $payload, string $body): ?array
    {
        $family = $this->family($source, $payload);
        if ($family === null) {
            return null;
        }

        $conversation = $conversation->fresh();
        if ($family === 'guided_prompt') {
            $request = filter_var($payload['incoming_message_id'] ?? null, FILTER_VALIDATE_INT);
            if ($request === false || $request < 1 || ! $this->isApplicable($conversation, $family)
                || (int) data_get($conversation->metadata, 'guided_scheduling.last_message_id') !== $request
                || ! $conversation->messages()->where('organization_id', $conversation->organization_id)
                    ->where('whatsapp_instance_id', $conversation->whatsapp_instance_id)
                    ->whereKey($request)->where('direction', 'inbound')->where('sender_type', 'contact')
                    ->where('status', 'received')->whereIn('message_type', ['text', 'audio'])->exists()) {
                return null;
            }

            return ['family' => $family, 'context' => $this->snapshot($conversation, $family),
                'options' => $this->hash($body), 'request' => $request];
        }
        $lines = preg_split('/\R/u', $body) ?: [];
        $options = array_values(array_filter($lines, static fn ($line) => preg_match('/^\*?\d+[.)]\*?\s/u', trim($line)) === 1));

        return [
            'family' => $family,
            'context' => $this->snapshot($conversation, $family),
            'options' => $this->hash($options === [] ? $body : $options),
            // Existing sales navigation explicitly requests a menu after order status.
            'request' => $payload['menu_request_id'] ?? (($payload['event_type'] ?? null) === 'event.flow.sectors_repeat'
                ? $conversation->messages()->where('direction', 'inbound')->max('id') : null),
        ];
    }

    public function isObsolete(OutboundMessageIntent $intent, Conversation $conversation): bool
    {
        $identity = $this->forIntent($intent);

        return $identity !== null && (! $this->isApplicable($conversation, $identity['family'])
            || ! hash_equals($identity['context'], $this->snapshot($conversation, $identity['family'])));
    }

    private function isApplicable(Conversation $conversation, string $family): bool
    {
        $metadata = $conversation->metadata ?? [];

        return match ($family) {
            'guided_prompt' => ! $conversation->requires_human && $conversation->bot_enabled
                && $conversation->assigned_user_id === null
                && $conversation->status !== 'closed'
                && data_get($metadata, 'guided_scheduling.handoff') !== true
                && (int) data_get($metadata, 'guided_scheduling.version') > 0
                && (in_array(data_get($metadata, 'guided_scheduling.stage'), ['service', 'professional', 'date', 'date_alternative', 'slot', 'confirm'], true)
                    || (data_get($metadata, 'guided_scheduling.stage') === 'group_intake'
                        && data_get($metadata, 'guided_scheduling.group.status') === 'collecting')),
            'public_departments' => (bool) ($metadata['awaiting_department_selection'] ?? false),
            'internal_entry' => (bool) ($metadata['awaiting_internal_menu_choice'] ?? false),
            'internal_departments' => (bool) ($metadata['awaiting_internal_department_selection'] ?? false),
            'ticket_departments' => (bool) ($metadata['awaiting_internal_ticket_department_selection'] ?? false),
            'sales_menu' => (bool) ($metadata['awaiting_sales_menu_choice'] ?? false),
            'event_menu', 'sector_menu' => ($metadata['event_sales_flow_active'] ?? false)
                && ($metadata['event_sales_flow_step'] ?? null) === ($family === 'event_menu' ? 'event_selection' : 'sector_selection'),
            default => true,
        };
    }

    public function forIntent(OutboundMessageIntent $intent): ?array
    {
        $identity = $intent->payload['contextual_identity'] ?? null;
        $family = $this->family($intent->source, [
            'source' => $intent->payload['legacy_source'] ?? null,
            'event_type' => $intent->payload['event_type'] ?? null,
        ]);

        return is_array($identity) && $family !== null && ($identity['family'] ?? null) === $family
            && preg_match('/^[a-f0-9]{64}$/D', (string) ($identity['context'] ?? '')) === 1
            && ($family !== 'guided_prompt' || (is_int($identity['request'] ?? null)
                && $identity['request'] > 0 && $identity['request'] === (int) ($intent->payload['incoming_message_id'] ?? 0)))
            && preg_match('/^[a-f0-9]{64}$/D', (string) ($identity['options'] ?? '')) === 1
            ? $identity : null;
    }

    private function family(OutboundMessageSource $source, array $payload): ?string
    {
        if (! in_array($source, [OutboundMessageSource::Automation, OutboundMessageSource::Bot], true)) {
            return null;
        }

        return match ([$payload['source'] ?? null, $payload['event_type'] ?? null]) {
            ['guided_scheduling', null] => 'guided_prompt',
            ['department_selection', 'department_selection.prompted'],
            ['department_selection', 'department_selection.invalid'] => 'public_departments',
            ['internal_service', 'internal_service.menu_prompted'],
            ['internal_service', 'internal_service.menu_invalid'] => 'internal_entry',
            ['internal_service', 'internal_service.department_prompted'],
            ['internal_service', 'internal_service.department_invalid'] => 'internal_departments',
            ['internal_service', 'internal_service.ticket_department_prompted'],
            ['internal_service', 'internal_service.ticket_department_invalid'] => 'ticket_departments',
            ['department_selection', 'department.initial_message'],
            ['department_initial_message', 'department.initial_message'] => 'department_greeting',
            ['sales_menu', 'sales_menu.prompted'],
            ['sales_menu', 'sales_menu.invalid_choice'] => 'sales_menu',
            ['event_sales_flow', 'event.flow.started'],
            ['event_sales_flow', 'event.flow.invalid_event'] => 'event_menu',
            ['event_sales_flow', 'event.flow.sectors'],
            ['event_sales_flow', 'event.flow.invalid_sector'],
            ['event_sales_flow', 'event.flow.sectors_repeat'] => 'sector_menu',
            default => ($payload['source'] ?? null) === 'auto_reply' ? 'auto_reply' : null,
        };
    }

    private function snapshot(Conversation $conversation, string $family): string
    {
        $metadata = $conversation->metadata ?? [];
        if ($family === 'guided_prompt') {
            $state = (array) data_get($metadata, 'guided_scheduling', []);

            return $this->hash([
                'v' => 1, 'organization' => $conversation->organization_id,
                'instance' => $conversation->whatsapp_instance_id, 'conversation' => $conversation->id,
                'department' => $conversation->current_department_id, 'status' => $conversation->status,
                'assigned_user' => $conversation->assigned_user_id, 'bot_enabled' => $conversation->bot_enabled,
                'requires_human' => $conversation->requires_human,
                'stage' => $state['stage'] ?? null, 'version' => $state['version'] ?? null,
                'generation' => $state['generation'] ?? null, 'last_message_id' => $state['last_message_id'] ?? null,
                'handoff' => $state['handoff'] ?? null, 'group_status' => data_get($state, 'group.status'),
                'group_step' => data_get($state, 'group.step'), 'active_index' => data_get($state, 'group.active_index'),
            ]);
        }
        $flow = [];
        if ($family !== 'department_greeting') {
            foreach (['awaiting_department_selection', 'awaiting_internal_menu_choice',
                'awaiting_internal_department_selection', 'awaiting_internal_ticket_department_selection',
                'awaiting_internal_registration', 'awaiting_internal_ticket_intake', 'awaiting_sales_menu_choice',
                'event_sales_flow_active', 'event_sales_flow_step', 'payment_flow_active'] as $key) {
                $flow[$key] = $metadata[$key] ?? null;
            }
            $flow['event_id'] = data_get($metadata, 'event_sales_flow_data.event_id');
        }
        $lifecycle = $conversation->events()->whereIn('event_type', [
            'conversation.created', 'conversation.reopened', 'conversation.closed', 'conversation.transferred',
            'conversation.department_selected', 'conversation.internal_department_selected',
            'conversation.assigned', 'conversation.automation_resumed',
        ])->max('id');
        $definitions = [];
        if (in_array($family, ['public_departments', 'internal_departments', 'ticket_departments'], true)) {
            $column = match ($family) {
                'public_departments' => 'is_public_entry',
                'internal_departments' => 'is_internal_entry',
                default => 'is_ticket_department',
            };
            $definitions = Department::query()->where('organization_id', $conversation->organization_id)
                ->where('is_active', true)->where($column, true)->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'slug', 'sort_order'])->toArray();
        } elseif ($family === 'event_menu') {
            $definitions = Event::query()->where('organization_id', $conversation->organization_id)
                ->where('status', Event::STATUS_ACTIVE)->where('sales_start_at', '<=', now())->where('sales_end_at', '>=', now())
                ->where(fn ($query) => $query->where('available_to_all_enabled_departments', true)
                    ->orWhereHas('departments', fn ($departments) => $departments->whereKey($conversation->current_department_id)))
                ->orderBy('id')
                ->get(['id', 'name', 'location', 'starts_at', 'sales_start_at', 'sales_end_at'])->toArray();
        } elseif ($family === 'sector_menu') {
            $definitions = EventSector::query()->where('organization_id', $conversation->organization_id)
                ->where('event_id', data_get($metadata, 'event_sales_flow_data.event_id'))->orderBy('id')
                ->get(['id', 'name', 'code', 'price', 'sequence', 'is_active'])->toArray();
        }
        $settings = app(AutomationSettingsService::class)->resolve($conversation->whatsappInstance()->first());
        $department = $conversation->currentDepartment()->first();

        return $this->hash([
            'v' => 1, 'organization' => $conversation->organization_id, 'instance' => $conversation->whatsapp_instance_id,
            'conversation' => $conversation->id, 'department' => $conversation->current_department_id,
            'status' => $conversation->status, 'assigned_user' => $conversation->assigned_user_id,
            'lifecycle' => $lifecycle, 'flow' => $flow, 'definitions' => $definitions,
            'department_configuration' => $department?->only([
                'is_active', 'initial_message', 'payment_enabled', 'event_table_sales_enabled', 'payment_provider',
            ]),
            'configuration' => array_intersect_key($settings, array_flip([
                'reopen_department_menu_enabled', 'reopen_department_menu_intro', 'internal_service_menu_intro',
                'auto_reply_enabled', 'auto_reply_message',
            ])),
        ]);
    }

    private function hash(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
