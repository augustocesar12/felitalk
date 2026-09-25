<?php

namespace App\Services\Operations;

use App\Models\ConversationMessage;
use App\Models\DomainEvent;
use App\Models\PlatformAuditLog;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class UncertainMessageReconciler
{
    public function reconcile(
        int $eventId,
        string $outcome,
        string $operator,
        string $evidenceReference,
        ?string $externalMessageId = null,
    ): void {
        if (! in_array($outcome, ['delivered', 'not_sent'], true)
            || ! preg_match('/^[a-zA-Z0-9_.@-]{3,100}$/', $operator)
            || ! preg_match('/^[a-zA-Z0-9_.:\/-]{8,200}$/', $evidenceReference)
            || ($outcome === 'delivered' && blank($externalMessageId))
            || ($outcome === 'delivered' && ! preg_match('/^[a-zA-Z0-9_.:-]{3,255}$/', (string) $externalMessageId))
            || ($outcome === 'not_sent' && filled($externalMessageId))) {
            throw new InvalidArgumentException('Informe outcome, operador e referencia de evidencia validos; delivered exige external ID.');
        }

        DB::transaction(function () use ($eventId, $outcome, $operator, $evidenceReference, $externalMessageId): void {
            $event = DomainEvent::query()->lockForUpdate()->findOrFail($eventId);
            $message = ConversationMessage::query()->lockForUpdate()->findOrFail((int) ($event->payload['message_id'] ?? 0));

            if ($event->type !== 'message.send_requested'
                || ! in_array($event->status, ['failed', 'processing'], true)
                || $message->organization_id !== $event->organization_id
                || $message->conversation_id !== $event->conversation_id
                || $message->direction !== 'outbound'
                || $message->status !== 'sending'
                || ($message->payload['delivery_uncertain'] ?? false) !== true) {
                throw new InvalidArgumentException('O evento e a mensagem nao formam um envio incerto conciliavel.');
            }

            if ($outcome === 'delivered') {
                $duplicate = ConversationMessage::query()
                    ->where('organization_id', $message->organization_id)
                    ->where('whatsapp_instance_id', $message->whatsapp_instance_id)
                    ->where('external_message_id', $externalMessageId)
                    ->where('id', '!=', $message->id)
                    ->exists();
                if ($duplicate) {
                    throw new InvalidArgumentException('External ID ja associado a outra mensagem do canal.');
                }
            }

            $payload = $message->payload ?? [];
            $payload['delivery_uncertain'] = false;
            $payload['requires_reconciliation'] = false;
            $payload['reconciliation'] = [
                'outcome' => $outcome,
                'evidence_reference' => $evidenceReference,
                'operator' => $operator,
                'at' => now()->toIso8601String(),
            ];
            $message->forceFill([
                'status' => $outcome === 'delivered' ? 'sent' : 'failed',
                'external_message_id' => $outcome === 'delivered' ? $externalMessageId : null,
                'payload' => $payload,
                'sent_at' => $outcome === 'delivered' ? ($message->sent_at ?? now()) : $message->sent_at,
            ])->save();
            $event->forceFill(['status' => 'completed', 'error' => null])->save();

            PlatformAuditLog::query()->create([
                'organization_id' => $message->organization_id,
                'action' => 'messaging.uncertain_reconciled',
                'route' => 'artisan messaging:reconcile',
                'metadata' => [
                    'event_id' => $event->id,
                    'message_id' => $message->id,
                    'outcome' => $outcome,
                    'operator' => $operator,
                    'evidence_reference' => $evidenceReference,
                    'external_id_recorded' => $outcome === 'delivered',
                ],
            ]);
        });
    }
}
