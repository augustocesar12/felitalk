<?php

namespace App\Services\Conversations;

use App\Models\AuditTrail;
use App\Models\Conversation;
use Illuminate\Support\Collection;

final class TimelineService
{
    /** @return Collection<int, array<string, mixed>> */
    public function forConversation(Conversation $conversation): Collection
    {
        $entries = collect();

        foreach ($conversation->events()->with(['user', 'department', 'fromDepartment', 'toDepartment', 'fromUser', 'toUser'])->get() as $event) {
            $entries->push($this->entry(
                $event->event_type,
                $event->description,
                $event->created_at,
                $event->fromDepartment || $event->toDepartment
                    ? ($event->fromDepartment?->name ?? 'Origem').' -> '.($event->toDepartment?->name ?? 'Destino')
                    : $event->department?->name,
                $event->fromUser || $event->toUser
                    ? ($event->fromUser?->name ?? 'Fila').' -> '.($event->toUser?->name ?? 'Fila')
                    : $event->user?->name,
                $event->metadata ?? [],
            ));
        }

        foreach ($conversation->messages()->with('senderUser')->get() as $message) {
            $entries->push($this->entry(
                'message',
                $message->direction === 'inbound' ? 'Mensagem recebida' : 'Mensagem enviada',
                $message->created_at,
                null,
                $message->senderUser?->name,
                ['message_id' => $message->id, 'message_type' => $message->message_type],
            ));
        }

        foreach ($conversation->assignments()->with(['fromAgent', 'toAgent', 'fromDepartment', 'toDepartment'])->get() as $assignment) {
            $entries->push($this->entry(
                $assignment->from_department_id === $assignment->to_department_id ? 'assignment' : 'transfer',
                $assignment->reason ?: 'Alteração de atribuição',
                $assignment->assigned_at,
                trim(($assignment->fromDepartment?->name ?? 'Fila').' -> '.($assignment->toDepartment?->name ?? 'Fila')),
                trim(($assignment->fromAgent?->name ?? 'Fila').' -> '.($assignment->toAgent?->name ?? 'Fila')),
            ));
        }

        foreach ($conversation->opportunities()->with(['stage', 'owner'])->get() as $opportunity) {
            $entries->push($this->entry('opportunity', $opportunity->title, $opportunity->created_at, null, $opportunity->owner?->name, [
                'opportunity_id' => $opportunity->id,
                'stage' => $opportunity->stage?->name,
            ]));
        }

        foreach (AuditTrail::query()->where('organization_id', $conversation->organization_id)
            ->where('entity_type', Conversation::class)->where('entity_id', (string) $conversation->id)->get() as $audit) {
            $entries->push($this->entry($this->auditType($audit->action), $audit->action, $audit->occurred_at, null, $audit->actor?->name, [
                'source' => $audit->source,
                'correlation_id' => $audit->correlation_id,
            ]));
        }

        return $entries->sortByDesc('created_at')->values();
    }

    private function auditType(string $action): string
    {
        return str_contains($action, 'sla') ? 'sla'
            : (str_contains($action, 'automation') ? 'automation' : 'status');
    }

    private function entry(string $type, ?string $description, mixed $createdAt, ?string $department = null, ?string $user = null, array $metadata = []): array
    {
        return [
            'type' => $type,
            'title' => $this->title($type),
            'description' => $description,
            'department_context' => $department,
            'user_context' => $user,
            'metadata' => $metadata,
            'created_at' => $createdAt,
        ];
    }

    private function title(string $type): string
    {
        return [
            'conversation.created' => 'Atendimento iniciado',
            'conversation.assigned' => 'Atendimento assumido',
            'conversation.transferred_department' => 'Transferencia de departamento',
            'conversation.transferred_user' => 'Transferencia de atendente',
            'conversation.closed' => 'Atendimento encerrado',
            'conversation.reopened' => 'Retorno para nova triagem',
            'message' => 'Mensagem',
            'assignment' => 'Atribuição',
            'transfer' => 'Transferência',
            'status' => 'Status',
            'sla' => 'SLA',
            'opportunity' => 'Oportunidade',
            'automation' => 'Automação',
            'meeting.created' => 'Videochamada criada',
            'meeting.started' => 'Videochamada iniciada',
            'meeting.participant_joined' => 'Participante entrou',
            'meeting.participant_left' => 'Participante saiu',
            'meeting.ended' => 'Videochamada encerrada',
            'meeting.failed' => 'Falha na videochamada',
            'customer.linked' => 'Cliente ERPRO vinculado',
            'appointment.created' => 'Agendamento criado',
        ][$type] ?? ucfirst(str_replace(['.', '_'], ' ', $type));
    }
}
