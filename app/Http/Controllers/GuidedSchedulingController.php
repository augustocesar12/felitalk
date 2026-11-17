<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ExternalReference;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingIntegrationException;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One tenant-scoped n8n event advances one conversation turn. */
final class GuidedSchedulingController extends Controller
{
    public function __construct(
        private readonly ErproSchedulingClient $erpro,
        private readonly OutboundIntentService $outbound,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $app = $request->attributes->get('integration_application');
        abort_unless(in_array('messages:send', $app->permissions ?? [], true), 403);
        abort_unless($app->organization->hasFeature('conversations'), 403);
        $data = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'message_id' => ['required', 'integer'],
        ]);
        $conversation = Conversation::query()->where('organization_id', $app->organization_id)
            ->findOrFail($data['conversation_id']);
        $message = ConversationMessage::query()->where('organization_id', $app->organization_id)
            ->where('conversation_id', $conversation->id)->findOrFail($data['message_id']);
        abort_unless($message->direction === 'inbound' && $message->message_type === 'text', 422);
        abort_unless($conversation->contact_id !== null && $conversation->origin !== 'internal_portal', 422);

        $pilotPhone = preg_replace('/\D+/', '', (string) config('guided_scheduling.pilot_phone'));
        $sender = preg_replace('/\D+/', '', (string) ($message->contact_phone ?: $conversation->contact?->phone));
        if ((int) $conversation->organization_id !== (int) config('guided_scheduling.pilot_organization_id')
            || $pilotPhone === '' || $sender !== $pilotPhone) {
            return response()->json(['status' => 'outside_pilot']);
        }

        $result = DB::transaction(function () use ($conversation, $message) {
            $conversation = Conversation::query()->lockForUpdate()->findOrFail($conversation->id);
            $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
            if ($message->id <= (int) ($state['last_message_id'] ?? 0)) {
                return ['status' => 'replayed', 'stage' => $state['stage'] ?? 'idle'];
            }
            $stage = (string) ($state['stage'] ?? 'idle');
            if (! $conversation->whatsappInstance?->is_active || $conversation->assigned_user_id
                || ($conversation->requires_human && $stage !== 'idle')) {
                return ['status' => 'human_or_channel_unavailable'];
            }

            $body = Str::lower(trim((string) $message->body));
            $body = preg_replace('/\s+/', ' ', $body);
            if ($stage === 'idle' && ! preg_match('/\b(agendar|agendamento|marcar horario|marcar horário|reservar)\b/u', $body)) {
                return ['status' => 'not_scheduling'];
            }
            if (in_array($body, ['atendente', 'humano', 'falar com atendente'], true)) {
                $conversation->requires_human = true;
                $conversation->bot_enabled = false;
                $state = ['stage' => 'idle'];
                $reply = 'Vou chamar um atendente para continuar seu atendimento.';
            } elseif (in_array($body, ['cancelar', 'sair'], true) && $stage !== 'idle') {
                $conversation->bot_enabled = false;
                $conversation->requires_human = true;
                $state = ['stage' => 'idle'];
                $reply = 'Tudo bem, interrompi este agendamento. Se quiser começar novamente, escreva agendar.';
            } elseif ($stage === 'idle') {
                $services = $this->options($conversation, 'services');
                $conversation->requires_human = false;
                $conversation->bot_enabled = true;
                $state = ['stage' => 'service', 'services' => $services];
                $reply = $this->menu('Qual serviço você deseja agendar?', $services);
            } elseif ($stage === 'service') {
                $selected = $this->choose($body, $state['services'] ?? []);
                if (! $selected) {
                    $reply = $this->menu('Escolha o número de um serviço:', $state['services'] ?? []);
                } else {
                    $professionals = $this->options($conversation, 'professionals', ['service_id' => $selected['id']]);
                    $state = ['stage' => 'professional', 'service' => $selected, 'professionals' => $professionals];
                    $reply = $this->menu('Com qual profissional?', $professionals);
                }
            } elseif ($stage === 'professional') {
                $selected = $this->choose($body, $state['professionals'] ?? []);
                if (! $selected) {
                    $reply = $this->menu('Escolha o número de um profissional:', $state['professionals'] ?? []);
                } else {
                    $state = ['stage' => 'date', 'service' => $state['service'], 'professional' => $selected];
                    $reply = 'Qual data você prefere? Envie no formato DD/MM/AAAA.';
                }
            } elseif ($stage === 'date') {
                $date = $this->parseDate($body);
                if (! $date) {
                    $reply = 'Envie uma data futura no formato DD/MM/AAAA.';
                } else {
                    $slots = $this->options($conversation, 'availability', [
                        'service_id' => $state['service']['id'],
                        'professional_id' => $state['professional']['id'], 'date' => $date,
                    ]);
                    if ($slots === []) {
                        $reply = 'Não há horários livres nessa data. Envie outra data no formato DD/MM/AAAA.';
                    } else {
                        $state['stage'] = 'slot';
                        $state['date'] = $date;
                        $state['slots'] = array_map(fn (array $slot) => [
                            'id' => (string) $slot['starts_at'], 'name' => (string) $slot['time'],
                        ], $slots);
                        $reply = $this->menu('Escolha um horário:', $state['slots']);
                    }
                }
            } elseif ($stage === 'slot') {
                $selected = $this->choose($body, $state['slots'] ?? []);
                if (! $selected) {
                    $reply = $this->menu('Escolha o número de um horário:', $state['slots'] ?? []);
                } else {
                    $state['stage'] = 'confirm';
                    $state['slot'] = $selected;
                    $reply = sprintf('Confirma %s com %s em %s às %s? Responda CONFIRMAR para criar a reserva ou CANCELAR.',
                        $state['service']['name'], $state['professional']['name'],
                        Carbon::parse($state['date'])->format('d/m/Y'), $selected['name']);
                }
            } elseif ($stage === 'confirm' && $body === 'confirmar') {
                $link = ExternalReference::query()->where([
                    'organization_id' => $conversation->organization_id,
                    'entity_type' => Contact::class, 'entity_id' => $conversation->contact_id,
                    'system' => 'erpro', 'resource_type' => 'customer',
                ])->first();
                if (! $link) {
                    $conversation->requires_human = true;
                    $conversation->bot_enabled = false;
                    $state = ['stage' => 'idle'];
                    $reply = 'Para concluir, um atendente precisa vincular seu cadastro à agenda. Já encaminhei seu atendimento.';
                } else {
                    try {
                        $booking = $this->erpro->postForAutomation($conversation->organization, 'appointments', [
                            'customer_id' => (int) $link->external_id,
                            'service_id' => (int) $state['service']['id'],
                            'professional_id' => (int) $state['professional']['id'],
                            'starts_at' => $state['slot']['id'],
                            'conversation_id' => (string) $conversation->id,
                            'contact_id' => (string) $conversation->contact_id,
                            'actor' => ['id' => 'n8n', 'name' => 'Atendimento guiado', 'role' => 'attendant'],
                        ], 'guided:'.$conversation->id.':'.$message->id);
                        $appointment = (array) $booking['data'];
                        $state = ['stage' => 'idle', 'appointment_id' => $appointment['id']];
                        $reply = sprintf('Agendamento confirmado: %s em %s às %s com %s. Valor: R$ %s.%s',
                            $appointment['service']['name'], Carbon::parse($appointment['starts_at_local'])->format('d/m/Y'),
                            Carbon::parse($appointment['starts_at_local'])->format('H:i'), $appointment['professional']['name'],
                            number_format((float) $appointment['price'], 2, ',', '.'),
                            filled($appointment['establishment_address'] ?? null) ? ' Endereço: '.$appointment['establishment_address'].'.' : '');
                    } catch (SchedulingIntegrationException $exception) {
                        if ($exception->status !== 409) {
                            throw $exception;
                        }
                        $state['stage'] = 'date';
                        unset($state['slot'], $state['slots']);
                        $reply = 'Esse horário não está mais disponível. Envie outra data no formato DD/MM/AAAA para consultar novamente.';
                    }
                }
            } else {
                $reply = 'Responda CONFIRMAR para criar a reserva ou CANCELAR para sair.';
            }

            $state['last_message_id'] = $message->id;
            $metadata = $conversation->metadata ?? [];
            $metadata['guided_scheduling'] = $state;
            $conversation->metadata = $metadata;
            $conversation->save();
            $outbound = $this->outbound->createSystemText($conversation, $reply,
                OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation,
                ['source' => 'guided_scheduling', 'incoming_message_id' => $message->id],
                idempotencyKey: 'guided-scheduling:'.$conversation->id.':'.$message->id);
            if ($outbound->status === 'pending') {
                $this->outbound->request($outbound);
            }

            return ['status' => 'processed', 'stage' => $state['stage'], 'reply_message_id' => $outbound->id];
        }, 3);

        return response()->json($result);
    }

    private function options(Conversation $conversation, string $path, array $query = []): array
    {
        try {
            return (array) ($this->erpro->getForAutomation($conversation->organization, $path, $query)['data'] ?? []);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
    }

    private function choose(string $answer, array $options): ?array
    {
        $index = filter_var($answer, FILTER_VALIDATE_INT);

        return $index !== false && $index >= 1 && $index <= count($options) ? $options[$index - 1] : null;
    }

    private function menu(string $title, array $options): string
    {
        if ($options === []) {
            return 'Não encontrei opções disponíveis. Digite ATENDENTE para receber ajuda.';
        }
        $lines = array_map(fn (int $index, array $item) => ($index + 1).'. '.$item['name'], array_keys($options), $options);

        return $title."\n".implode("\n", $lines).'\nDigite o número ou ATENDENTE.';
    }

    private function parseDate(string $value): ?string
    {
        try {
            $date = Carbon::createFromFormat('!d/m/Y', $value);

            return $date && $date->format('d/m/Y') === $value && $date->gte(now()->startOfDay()) && $date->lte(now()->addMonths(3))
                ? $date->format('Y-m-d') : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
