<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\GuidedGroupCustomerFlow;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ConfirmGuidedGroupBooking implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $organizationId, public int $conversationId, public string $operationKey) {}

    public function handle(TenantContext $tenants, ErproSchedulingClient $erpro, OutboundIntentService $outbound): void
    {
        $tenants->run($this->organizationId, function () use ($erpro, $outbound): void {
            DB::transaction(function () use ($erpro, $outbound): void {
                $conversation = Conversation::query()->where('organization_id', $this->organizationId)->lockForUpdate()->find($this->conversationId);
                if (! $conversation) {
                    return;
                }
                $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
                $attempt = data_get($state, 'group.booking_attempt');
                if (data_get($state, 'group.status') !== 'booking_pending' || ($attempt['key'] ?? null) !== $this->operationKey) {
                    return;
                }
                $flow = app(GuidedGroupCustomerFlow::class);
                $policy = app(ServicesAutomationPolicy::class);
                if (! GuidedGroupCustomerFlow::enabled($conversation) || $policy->blockReason($conversation) !== null
                    || $conversation->status === 'closed' || ! $conversation->bot_enabled || $conversation->requires_human
                    || ! $flow->currentIdentity($conversation, $state['group']['requests'])
                    || CarbonImmutable::parse($attempt['confirmed_at'])->addMinutes(5)->isPast()
                    || ConversationMessage::query()->where('organization_id', $this->organizationId)->where('conversation_id', $this->conversationId)
                        ->where('direction', 'inbound')->where('id', '>', $attempt['confirmation_message_id'])->exists()) {
                    $this->handoff($conversation, $state);

                    return;
                }
                try {
                    $remote = $erpro->postForAutomation($conversation->organization, 'appointment-groups', $attempt['payload'], $attempt['key']);
                    $appointments = $remote['data'] ?? [];
                    if (! is_array($appointments) || ! array_is_list($appointments) || count($appointments) !== count($attempt['payload']['items'])) {
                        throw new \RuntimeException('Incomplete group result.');
                    }
                    $results = [];
                    foreach ($appointments as $index => $item) {
                        $expected = $attempt['payload']['items'][$index];
                        if (blank($item['id'] ?? null) || (string) ($item['customer_id'] ?? '') !== (string) $expected['customer_id']
                            || ($item['beneficiary_name'] ?? null) !== ($expected['beneficiary_name'] ?? null)
                            || (string) data_get($item, 'service.id') !== (string) $expected['service_id']
                            || (string) data_get($item, 'professional.id') !== (string) $expected['professional_id']
                            || ! in_array($item['status'] ?? '', ['agendado', 'confirmado'], true)
                            || blank($item['starts_at'] ?? null) || ! CarbonImmutable::parse($item['starts_at'])->equalTo(CarbonImmutable::parse($expected['starts_at']))) {
                            throw new \RuntimeException('Divergent group result.');
                        }
                        $results[] = ['id' => (string) $item['id'], 'status' => $item['status'], 'starts_at' => $item['starts_at']];
                        if (isset($expected['beneficiary_name'])) {
                            $results[array_key_last($results)]['beneficiary_name'] = $expected['beneficiary_name'];
                        }
                    }
                    if (count(array_unique(array_column($results, 'id'))) !== count($results)) {
                        throw new \RuntimeException('Duplicate group result.');
                    }
                } catch (Throwable $exception) {
                    $this->handoff($conversation, $state);

                    return;
                }
                $state['group']['booking_attempt']['result'] = $results;
                $state['group']['status'] = 'confirmed';
                $state['stage'] = 'idle';
                $this->save($conversation, $state);
                $conversation->events()->create(['organization_id' => $this->organizationId, 'department_id' => $conversation->current_department_id,
                    'event_type' => 'appointment.group_confirmed', 'description' => 'Grupo confirmado pelo cliente e registrado no ERPRO.',
                    'metadata' => ['appointment_ids' => array_column($results, 'id'), 'confirmation_message_id' => $attempt['confirmation_message_id']]]);
                $message = $outbound->createSystemText($conversation, 'Agendamentos confirmados no ERPRO! Foram registradas '.count($results).' reservas nos horários da proposta aceita.',
                    OutboundMessageSource::Automation, OutboundMessagePurpose::Transactional, ['source' => 'guided_group_booking'],
                    idempotencyKey: 'group-confirmed:'.$attempt['key']);
                if ($message->status === 'pending') {
                    $outbound->request($message);
                }
            });
        });
    }

    private function handoff(Conversation $conversation, array $state): void
    {
        $state['handoff'] = true;
        $conversation->requires_human = true;
        $conversation->bot_enabled = false;
        $this->save($conversation, $state);
        $conversation->events()->create(['organization_id' => $this->organizationId, 'department_id' => $conversation->current_department_id,
            'event_type' => 'appointment.group_reconciliation_required', 'description' => 'Tentativa de grupo preservada; conciliação necessária.']);
    }

    private function save(Conversation $conversation, array $state): void
    {
        $state['version'] = (int) $state['version'] + 1;
        $metadata = $conversation->metadata ?? [];
        $metadata['guided_scheduling'] = $state;
        $conversation->metadata = $metadata;
        $conversation->save();
    }
}
