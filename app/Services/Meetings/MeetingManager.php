<?php

namespace App\Services\Meetings;

use App\Contracts\Meetings\MeetingProvider;
use App\Data\Meetings\CreateMeetingDTO;
use App\Models\Conversation;
use App\Models\Meeting;
use App\Models\User;
use App\Services\Messaging\DomainEventBus;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class MeetingManager
{
    public function __construct(
        private readonly MeetingProvider $provider,
        private readonly OutboundIntentService $outboundIntents,
        private readonly OutboundDispatchService $outboundDispatch,
        private readonly DomainEventBus $events,
    ) {}

    public function create(Conversation $conversation, User $actor, string $key): Meeting
    {
        $conversation->loadMissing(['contact', 'whatsappInstance', 'organization']);
        if (! $conversation->contact?->phone || ! $conversation->whatsappInstance?->canSendOutboundMessages()) {
            throw new RuntimeException('A conversa precisa de contato e canal WhatsApp ativo.');
        }

        $meeting = Meeting::query()->firstOrCreate(
            ['organization_id' => $conversation->organization_id, 'idempotency_key' => $key],
            ['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
                'created_by' => $actor->id, 'provider' => 'felimeet', 'status' => 'creating']
        );
        if ($meeting->conversation_id !== $conversation->id || $meeting->created_by !== $actor->id) {
            throw new RuntimeException('Chave de operação já utilizada.');
        }
        if ($meeting->remote_meeting_id || $meeting->status === 'failed') {
            return $meeting;
        }

        try {
            $remote = $this->provider->create(new CreateMeetingDTO(
                $conversation->organization_id, 'Videoatendimento', $conversation->id, null,
                ['source' => 'felitalk', 'external_reference' => 'conversation:'.$conversation->id,
                    'idempotency_key' => $key]
            ));
            $meeting->update([
                'remote_meeting_id' => $remote->id, 'status' => $remote->status === 'created' ? 'waiting' : $remote->status,
                'host_url' => $remote->hostUrl ?: $remote->joinUrl,
                'guest_url' => $remote->guestUrl, 'expires_at' => $remote->expiresAt,
            ]);
            $this->record($meeting, 'meeting.created', 'Videochamada criada.');
        } catch (\Throwable $error) {
            $meeting->update(['status' => 'failed']);
            throw $error;
        }

        return $meeting;
    }

    public function invite(Meeting $meeting, User $actor): void
    {
        $conversation = $meeting->conversation()->with(['contact', 'whatsappInstance', 'organization'])->firstOrFail();
        $url = $meeting->guest_url;
        if (! $url || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            throw new RuntimeException('FeliMeet ainda não forneceu um convite HTTPS para o cliente.');
        }
        if (! $conversation->contact?->phone || ! $conversation->whatsappInstance?->canSendOutboundMessages()) {
            throw new RuntimeException('O canal WhatsApp não está disponível para o convite.');
        }

        $message = DB::transaction(function () use ($conversation, $actor, $meeting, $url) {
            $message = $this->outboundIntents->createHumanText($conversation, $actor, 'Entre na videochamada: '.$url);
            $message->update(['payload' => array_merge($message->payload ?? [], ['meeting_id' => $meeting->id])]);

            return $message;
        });
        // FeliMeet invitations remain synchronous, but still cross the Governor boundary.
        $this->outboundDispatch->dispatch($message);
        if ($message->fresh()->status === 'failed') {
            throw new RuntimeException('O convite foi registrado, mas o WhatsApp recusou o envio.');
        }
    }

    public function end(Meeting $meeting): Meeting
    {
        if (! $meeting->remote_meeting_id) {
            throw new RuntimeException('A reunião ainda não foi criada no FeliMeet.');
        }
        $remote = $this->provider->end($meeting->remote_meeting_id);
        $meeting->update(['status' => $remote->status, 'ended_at' => $remote->endedAt ?: now()]);
        $this->record($meeting, 'meeting.ended', 'Videochamada encerrada.');

        return $meeting;
    }

    public function refresh(Meeting $meeting): Meeting
    {
        if (! $meeting->remote_meeting_id) {
            throw new RuntimeException('A reunião ainda não foi criada no FeliMeet.');
        }

        $remote = $this->provider->get($meeting->remote_meeting_id);
        if (! in_array($remote->status, ['creating', 'created', 'waiting', 'active', 'ended', 'cancelled', 'failed'], true)) {
            throw new RuntimeException('O FeliMeet retornou um estado de reunião desconhecido.');
        }

        $status = $remote->status === 'created' ? 'waiting' : $remote->status;
        if (in_array($meeting->status, ['ended', 'cancelled', 'failed'], true)
            && ! in_array($status, ['ended', 'cancelled', 'failed'], true)) {
            return $meeting;
        }

        $changes = ['status' => $status];
        if ($remote->hostUrl || $remote->joinUrl) {
            $changes['host_url'] = $remote->hostUrl ?: $remote->joinUrl;
        }
        if ($remote->guestUrl) {
            $changes['guest_url'] = $remote->guestUrl;
        }
        if ($remote->expiresAt) {
            $changes['expires_at'] = $remote->expiresAt;
        }
        if ($remote->startsAt) {
            $changes['started_at'] = $remote->startsAt;
        }
        if ($remote->endedAt) {
            $changes['ended_at'] = $remote->endedAt;
        }
        $previousStatus = $meeting->status;
        $meeting->update($changes);

        if ($previousStatus !== $status && in_array($status, ['active', 'ended', 'cancelled', 'failed'], true)) {
            $event = match ($status) {
                'active' => 'meeting.started',
                'failed' => 'meeting.failed',
                default => 'meeting.ended',
            };
            $this->record($meeting, $event, match ($status) {
                'active' => 'Videochamada iniciada.',
                'failed' => 'Falha na videochamada.',
                default => 'Videochamada encerrada.',
            }, ['source' => 'status_refresh']);
        }

        return $meeting;
    }

    public function record(Meeting $meeting, string $event, string $description, array $metadata = []): void
    {
        $meeting->conversation->events()->create([
            'organization_id' => $meeting->organization_id,
            'department_id' => $meeting->conversation->current_department_id,
            'user_id' => $meeting->created_by,
            'event_type' => $event,
            'description' => $description,
            'metadata' => array_merge(['meeting_id' => $meeting->id], $metadata),
        ]);
        $this->events->record($meeting->organization_id, $meeting->conversation_id, $event,
            array_merge(['meeting_id' => $meeting->id, 'status' => $meeting->status], $metadata),
            $event.':'.$meeting->id.':'.($metadata['event_id'] ?? 'local'));
    }
}
