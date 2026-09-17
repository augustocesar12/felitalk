<?php

namespace App\Http\Controllers;

use App\Data\Meetings\MeetingWebhookDTO;
use App\Models\Meeting;
use App\Services\Meetings\MeetingAccess;
use App\Services\Meetings\MeetingManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FeliMeetWebhookController extends Controller
{
    public function __invoke(Request $request, MeetingAccess $access, MeetingManager $manager): JsonResponse
    {
        $secret = (string) config('felimeet.webhook_secret');
        $timestamp = $request->header('X-FeliMeet-Timestamp');
        $signature = $request->header('X-FeliMeet-Signature');
        if ($secret === '' || ! ctype_digit((string) $timestamp)
            || abs(now()->timestamp - (int) $timestamp) > (int) config('felimeet.webhook_tolerance', 300)
            || ! is_string($signature)
            || ! hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret),
                str_replace('sha256=', '', $signature))) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        try {
            $event = MeetingWebhookDTO::fromArray($request->json()->all());
        } catch (\Throwable) {
            return response()->json(['error' => 'invalid_event'], 422);
        }
        $meeting = Meeting::query()->where('provider', 'felimeet')
            ->where('remote_meeting_id', $event->meetingId)->first();
        if (! $meeting || ! $access->enabled($meeting->organization)
            || (int) ($event->payload['organization_id'] ?? 0) !== $meeting->organization_id
            || ($event->payload['external_reference'] ?? null) !== 'conversation:'.$meeting->conversation_id) {
            return response()->json(['error' => 'unknown_meeting'], 404);
        }
        $eventId = (string) ($event->payload['event_id'] ?? '');
        if ($eventId === '' || strlen($eventId) > 128) {
            return response()->json(['error' => 'missing_event_id'], 422);
        }

        $recorded = DB::transaction(function () use ($event, $eventId, $meeting, $manager): bool {
            $inserted = DB::table('meeting_webhook_receipts')->insertOrIgnore([
                'meeting_id' => $meeting->id, 'event_id' => $eventId, 'created_at' => now(),
            ]);
            if (! $inserted) return false;
            $type = match ($event->event) {
                'participant.joined' => 'meeting.participant_joined',
                'participant.left' => 'meeting.participant_left',
                'meeting.cancelled' => 'meeting.ended',
                default => $event->event,
            };
            $status = match ($event->event) {
                'meeting.started' => 'active',
                'meeting.ended' => 'ended',
                'meeting.cancelled' => 'cancelled',
                'meeting.failed' => 'failed',
                'meeting.created' => 'waiting',
                default => null,
            };
            if ($status && ! in_array($meeting->status, ['ended', 'cancelled', 'failed'], true)
                && ! ($meeting->status === 'active' && $status === 'waiting')) {
                $meeting->update(array_filter([
                    'status' => $status,
                    'started_at' => $status === 'active' ? $event->occurredAt : null,
                    'ended_at' => in_array($status, ['ended', 'cancelled', 'failed'], true) ? $event->occurredAt : null,
                ], fn ($value) => $value !== null));
            }
            $manager->record($meeting, $type, match ($type) {
                'meeting.started' => 'Videochamada iniciada.',
                'meeting.participant_joined' => 'Participante entrou na videochamada.',
                'meeting.participant_left' => 'Participante saiu da videochamada.',
                'meeting.ended' => 'Videochamada encerrada.',
                'meeting.failed' => 'Falha na videochamada.',
                default => 'Videochamada criada.',
            }, ['event_id' => $eventId, 'participant_id' => $event->participantId]);

            return true;
        });

        return response()->json(['received' => true, 'duplicate' => ! $recorded]);
    }
}
