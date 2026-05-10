<?php

namespace App\Services\WhatsApp;

use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\ConversationMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ConversationSlaService
{
    /**
     * @return array<string, mixed>
     */
    public function metricsForConversation(Conversation $conversation): array
    {
        $conversation->loadMissing(['currentDepartment', 'messages', 'events']);

        $departmentReferenceAt = $this->departmentReferenceAt($conversation);
        $assignedReferenceAt = $this->assignedReferenceAt($conversation);
        $departmentResponseAt = $this->departmentResponseAt($conversation, $departmentReferenceAt);
        $attendantResponseAt = $this->attendantResponseAt($conversation, $assignedReferenceAt);

        $departmentTarget = $conversation->currentDepartment?->sla_department_first_response_minutes;
        $attendantTarget = $departmentTarget;
        $notifyResponsibleAfter = $conversation->currentDepartment?->sla_notify_responsible_after_minutes;
        $notifyAttendantAfter = $conversation->currentDepartment?->sla_notify_attendant_after_minutes;

        return [
            'department' => $this->buildSlaBlock(
                $departmentReferenceAt,
                $departmentResponseAt,
                $departmentTarget,
                $notifyResponsibleAfter
            ),
            'attendant' => $this->buildSlaBlock(
                $assignedReferenceAt,
                $attendantResponseAt,
                $attendantTarget,
                $notifyAttendantAfter
            ),
        ];
    }

    /**
     * @param Collection<int, Conversation> $conversations
     * @return array<string, int>
     */
    public function summarize(Collection $conversations): array
    {
        $summary = [
            'department_overdue' => 0,
            'department_late' => 0,
            'department_at_risk' => 0,
            'attendant_overdue' => 0,
            'attendant_late' => 0,
            'attendant_at_risk' => 0,
        ];

        foreach ($conversations as $conversation) {
            $metrics = $this->metricsForConversation($conversation);

            foreach (['department', 'attendant'] as $scope) {
                $status = $metrics[$scope]['status'];
                if ($status === 'overdue') {
                    $summary[$scope . '_overdue']++;
                } elseif ($status === 'late') {
                    $summary[$scope . '_late']++;
                } elseif ($status === 'at_risk') {
                    $summary[$scope . '_at_risk']++;
                }
            }
        }

        return $summary;
    }

    private function departmentReferenceAt(Conversation $conversation): CarbonInterface
    {
        $relevant = collect($conversation->events)
            ->filter(function (ConversationEvent $event) use ($conversation) {
                if ($event->to_department_id === $conversation->current_department_id
                    && in_array($event->event_type, ['conversation.transferred_department', 'conversation.department_selected', 'conversation.internal_department_selected'], true)) {
                    return true;
                }

                return $event->department_id === $conversation->current_department_id
                    && in_array($event->event_type, ['conversation.internal_created', 'conversation.created', 'conversation.auto_routed_department'], true);
            })
            ->sortByDesc('created_at')
            ->first();

        return $relevant?->created_at ?? $conversation->created_at ?? now();
    }

    private function assignedReferenceAt(Conversation $conversation): ?CarbonInterface
    {
        if (! $conversation->assigned_user_id) {
            return null;
        }

        $transferEvent = collect($conversation->events)
            ->filter(fn (ConversationEvent $event) => $event->to_user_id === $conversation->assigned_user_id
                && $event->event_type === 'conversation.transferred_user')
            ->sortByDesc('created_at')
            ->first();

        return $transferEvent?->created_at ?? $conversation->assigned_at;
    }

    private function departmentResponseAt(Conversation $conversation, CarbonInterface $referenceAt): ?CarbonInterface
    {
        return collect($conversation->messages)
            ->first(fn (ConversationMessage $message) => $message->direction === 'outbound'
                && $message->department_id === $conversation->current_department_id
                && $message->created_at?->greaterThanOrEqualTo($referenceAt))
            ?->created_at;
    }

    private function attendantResponseAt(Conversation $conversation, ?CarbonInterface $referenceAt): ?CarbonInterface
    {
        if (! $referenceAt || ! $conversation->assigned_user_id) {
            return null;
        }

        return collect($conversation->messages)
            ->first(fn (ConversationMessage $message) => $message->direction === 'outbound'
                && $message->sender_user_id === $conversation->assigned_user_id
                && $message->created_at?->greaterThanOrEqualTo($referenceAt))
            ?->created_at;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSlaBlock(
        ?CarbonInterface $referenceAt,
        ?CarbonInterface $responseAt,
        ?int $targetMinutes,
        ?int $notifyAfterMinutes
    ): array {
        if (! $referenceAt || ! $targetMinutes) {
            return [
                'status' => 'not_configured',
                'reference_at' => $referenceAt,
                'response_at' => $responseAt,
                'deadline_at' => null,
                'notify_at' => null,
                'elapsed_minutes' => null,
                'remaining_minutes' => null,
            ];
        }

        $deadlineAt = Carbon::parse($referenceAt)->copy()->addMinutes($targetMinutes);
        $notifyAt = $notifyAfterMinutes ? Carbon::parse($referenceAt)->copy()->addMinutes($notifyAfterMinutes) : null;

        if ($responseAt) {
            $elapsed = Carbon::parse($referenceAt)->diffInMinutes($responseAt);

            return [
                'status' => $responseAt->lessThanOrEqualTo($deadlineAt) ? 'on_time' : 'late',
                'reference_at' => $referenceAt,
                'response_at' => $responseAt,
                'deadline_at' => $deadlineAt,
                'notify_at' => $notifyAt,
                'elapsed_minutes' => $elapsed,
                'remaining_minutes' => 0,
            ];
        }

        $now = now();
        $remaining = $now->lessThan($deadlineAt) ? $now->diffInMinutes($deadlineAt, false) : 0;
        $status = $now->greaterThan($deadlineAt)
            ? 'overdue'
            : ($notifyAt && $now->greaterThanOrEqualTo($notifyAt) ? 'at_risk' : 'pending');

        return [
            'status' => $status,
            'reference_at' => $referenceAt,
            'response_at' => null,
            'deadline_at' => $deadlineAt,
            'notify_at' => $notifyAt,
            'elapsed_minutes' => Carbon::parse($referenceAt)->diffInMinutes($now),
            'remaining_minutes' => max(0, $remaining),
        ];
    }
}
