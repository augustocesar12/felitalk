<?php

namespace App\Services\Sla;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\SlaPolicy;
use App\Services\Messaging\DomainEventBus;
use App\Tenancy\TenantContext;

final readonly class SlaService
{
    public function __construct(private TenantContext $tenantContext, private DomainEventBus $events) {}

    public function initialize(Conversation $conversation): Conversation
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $policy = $this->policyFor($conversation);

        if (! $policy) {
            return $conversation;
        }

        $startedAt = $conversation->created_at ?? now();
        $conversation->forceFill([
            'first_response_due_at' => $startedAt->copy()->addMinutes($policy->first_response_minutes),
            'resolution_due_at' => $startedAt->copy()->addMinutes($policy->resolution_minutes),
        ])->save();

        return $conversation;
    }

    public function registerFirstResponse(ConversationMessage $message): void
    {
        if ($message->direction !== 'outbound') {
            return;
        }

        $conversation = $message->conversation;
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);

        if ($conversation->first_responded_at === null) {
            $conversation->forceFill([
                'first_responded_at' => $message->created_at ?? now(),
                'first_response_at' => $conversation->first_response_at ?? $message->created_at ?? now(),
            ])->save();
        }
    }

    public function evaluate(Conversation $conversation): array
    {
        $this->tenantContext->assertOrganization((int) $conversation->organization_id);
        $now = now();
        $warning = false;
        $breached = false;
        $warningAt = $conversation->first_responded_at === null ? $conversation->first_response_due_at : $conversation->resolution_due_at;

        if ($warningAt && $now->greaterThanOrEqualTo($warningAt->copy()->subMinutes(5)) && $now->lessThan($warningAt)) {
            $warning = true;
            $this->recordOnce($conversation, 'sla.warning', $warningAt->toISOString());
        }

        if (($conversation->first_responded_at === null && $conversation->first_response_due_at?->isPast())
            || ($conversation->resolved_at === null && $conversation->resolution_due_at?->isPast())) {
            $breached = true;
            if ($conversation->breached_at === null) {
                $conversation->forceFill(['breached_at' => $now])->save();
                $this->events->record($conversation->organization_id, $conversation->id, 'sla.breached',
                    ['conversation_id' => $conversation->id], 'sla:breached:'.$conversation->id);
            }
        } elseif ($conversation->breached_at !== null) {
            $conversation->forceFill(['breached_at' => null])->save();
            $this->events->record($conversation->organization_id, $conversation->id, 'sla.recovered',
                ['conversation_id' => $conversation->id], 'sla:recovered:'.$conversation->id.':'.$now->timestamp);
        }

        return ['warning' => $warning, 'breached' => $breached];
    }

    private function policyFor(Conversation $conversation): ?SlaPolicy
    {
        return SlaPolicy::query()
            ->where('organization_id', $this->tenantContext->id())
            ->where('priority', $conversation->priority)
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('department_id', $conversation->current_department_id)->orWhereNull('department_id'))
            ->orderByRaw('department_id is null')
            ->first();
    }

    private function recordOnce(Conversation $conversation, string $type, string $dueAt): void
    {
        $this->events->record($conversation->organization_id, $conversation->id, $type,
            ['conversation_id' => $conversation->id, 'due_at' => $dueAt], $type.':'.$conversation->id.':'.$dueAt);
    }
}
