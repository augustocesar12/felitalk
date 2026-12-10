<?php

namespace App\Services\Scheduling;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ExternalReference;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final class GuidedGroupCustomerFlow
{
    public static function enabled(Conversation $conversation): bool
    {
        return data_get($conversation->organization->settings, 'services_automation.group_customer_confirmation_enabled') === true
            && data_get($conversation->organization->settings, 'services_automation.group_booking_enabled') === true
            && data_get($conversation->organization->settings, 'services_automation.group_intake_enabled') === true;
    }

    public function offerText(array $offer, string $timezone): string
    {
        $lines = array_map(fn (array $item) => '• '.$item['beneficiary'].' — '.$item['service_name'].' — '.$item['professional_name']
            .' — '.CarbonImmutable::parse($item['starts_at'])->setTimezone($timezone)->format('d/m/Y H:i')
            .' — R$ '.number_format((float) $item['expected_price'], 2, ',', '.'), $offer['items']);

        return "Confira os horários propostos (ainda não reservados):\n\n".implode("\n", $lines)
            ."\n\nPara reservar todos, responda CONFIRMAR GRUPO ".$offer['code'].'. Para desistir, responda CANCELAR.';
    }

    public function currentIdentity(Conversation $conversation, array $entries): bool
    {
        $links = ExternalReference::query()->where([
            'organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
        ])->get();
        foreach ($entries as $entry) {
            $id = (int) data_get($entry, 'identity.customer_id');
            if ($id < 1 || data_get($entry, 'identity.status') !== 'operator_verified') {
                return false;
            }
            if (data_get($entry, 'identity.mode') === 'requester_beneficiary') {
                $name = data_get($entry, 'beneficiary.declared_name');
                if (data_get($conversation->organization->settings, 'services_automation.group_requester_beneficiaries_enabled') !== true
                    || data_get($entry, 'beneficiary.type') === 'self'
                    || ! is_string($name) || mb_strlen($name) < 3 || mb_strlen($name) > 150
                    || preg_match("/^[\\p{L}][\\p{L} .'-]+$/u", $name) !== 1
                    || $links->count() !== 1 || (int) $links->first()->external_id !== $id) {
                    return false;
                }

                continue;
            }
            if (data_get($entry, 'beneficiary.type') === 'self' && ($links->count() !== 1 || (int) $links->first()->external_id !== $id)) {
                return false;
            }
            if (data_get($entry, 'beneficiary.type') !== 'self' && $links->contains(fn ($link) => (int) $link->external_id === $id)) {
                return false;
            }
        }

        return $entries !== [];
    }

    /** The caller holds the conversation row lock; there is no remote write here. */
    public function advance(Conversation $conversation, array &$state, string $text, int $messageId): array
    {
        $group = &$state['group'];
        $offer = $group['customer_offer'] ?? [];
        $answer = Str::upper(trim($text));
        if (! self::enabled($conversation) || ! $this->currentIdentity($conversation, $group['requests'])
            || blank($offer['expires_at'] ?? null) || ! CarbonImmutable::parse($offer['expires_at'])->isFuture()) {
            $group['status'] = 'awaiting_human';
            unset($group['customer_offer'], $group['planning']);

            return ['reply' => 'A proposta expirou ou precisa de revisão. Nenhum novo horário foi reservado. A equipe vai ajudar.', 'handoff' => true];
        }
        if (in_array($answer, ['CANCELAR', 'DESISTIR'], true)) {
            $group['status'] = 'cancelled';
            $state['stage'] = 'idle';
            unset($group['customer_offer'], $group['planning']);

            return ['reply' => 'Solicitação cancelada. Nenhum horário foi reservado.', 'handoff' => false];
        }
        if (in_array(Str::ascii($answer), ['ATENDENTE', 'HUMANO', 'ALTERAR', 'OUTRO HORARIO', 'OUTRA OPCAO'], true)) {
            $group['status'] = 'awaiting_human';
            unset($group['customer_offer'], $group['planning']);

            return ['reply' => 'Vou pedir à equipe que revise sua proposta. Nenhum horário foi reservado.', 'handoff' => true];
        }
        if (! hash_equals('CONFIRMAR GRUPO '.$offer['code'], $answer)) {
            return ['reply' => $this->offerText($offer, $conversation->organization->timezone ?: 'America/Sao_Paulo'), 'handoff' => false];
        }
        $items = array_map(fn (array $item) => array_intersect_key($item, array_flip(['customer_id', 'service_id', 'professional_id', 'starts_at', 'expected_price', 'expected_duration', 'beneficiary_name'])), $offer['items']);
        $group['booking_attempt'] = [
            'offer_id' => $offer['id'],
            'key' => 'group:'.hash('sha256', $conversation->organization_id.':'.$conversation->id.':'.$offer['id']),
            'payload' => ['confirmed' => true, 'conversation_id' => (string) $conversation->id, 'contact_id' => (string) $conversation->contact_id,
                'actor' => ['id' => 'n8n', 'name' => 'Agendamento guiado de grupo', 'role' => 'attendant'], 'items' => $items],
            'confirmed_by' => $offer['released_by'],
            'confirmed_at' => now()->toISOString(),
            'confirmation_message_id' => $messageId,
            'result' => null,
        ];
        $group['status'] = 'booking_pending';

        return ['reply' => 'Confirmação recebida. Vou verificar e registrar os horários no ERPRO. A reserva só estará concluída após a confirmação do sistema.', 'handoff' => false, 'dispatch' => true];
    }
}
