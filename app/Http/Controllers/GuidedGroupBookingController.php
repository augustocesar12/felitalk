<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\ExternalReference;
use App\Services\Messaging\ConversationHandoffService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\GroupSlotPlanner;
use App\Services\Scheduling\GuidedGroupCustomerFlow;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use App\Services\Scheduling\ServicesAutomationPolicy;
use App\Services\WhatsApp\ConversationPermissionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class GuidedGroupBookingController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ConversationPermissionService $permissions,
        private readonly ErproSchedulingClient $erpro,
        private readonly GroupSlotPlanner $planner,
    ) {}

    public function state(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeGroup($request, $conversation);
        $state = $this->stateOf($conversation);

        return response()->json(['data' => $this->publicState($state)]);
    }

    public function plan(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeGroup($request, $conversation);
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'relationship' => ['required', 'in:independent,consecutive,simultaneous'],
        ]);
        $state = $this->stateOf($conversation);
        abort_unless($state['version'] === (int) $input['expected_version'] && $state['group']['status'] === 'awaiting_human', 409);
        $entries = $state['group']['requests'];
        $jobs = [];
        foreach ($entries as $entry) {
            $customer = $this->verifiedCustomer($conversation, $entry);
            $date = $entry['date'] ?? null;
            abort_unless(is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date), 422, 'Informe a data de cada beneficiário.');
            foreach ($entry['services'] as $service) {
                $jobs[] = ['request_id' => $entry['id'], 'customer_id' => $customer, 'service_id' => (int) $service['id'],
                    'service_name' => $service['name'], 'beneficiary' => $entry['beneficiary']['declared_name'] ?? $entry['beneficiary']['label'], 'date' => $date];
                if (data_get($entry, 'identity.mode') === 'requester_beneficiary') {
                    $jobs[array_key_last($jobs)]['beneficiary_name'] = $entry['beneficiary']['declared_name'];
                }
            }
        }
        abort_unless(count($jobs) >= 2 && count($jobs) <= 12, 422, 'Selecione de 2 a 12 serviços. Use a agenda individual para uma única reserva.');
        if ($input['relationship'] === 'simultaneous') {
            abort_unless(count(array_unique(array_column($jobs, 'customer_id'))) === count($jobs), 422, 'Para atendimento simultâneo, escolha um serviço por beneficiário.');
        }

        $cache = [];
        $calls = 0;
        $limited = false;
        $candidates = [];
        foreach ($jobs as $job) {
            $choices = [];
            $serviceKey = 'p:'.$job['service_id'];
            if (! array_key_exists($serviceKey, $cache)) {
                $calls += 1;
                abort_if($calls > 24, 422, 'Consulta de grupo excedeu o limite; divida as solicitações.');
                $cache[$serviceKey] = $this->get($request, $conversation, 'professionals', ['service_id' => $job['service_id']])['data'] ?? [];
            }
            $professionals = $cache[$serviceKey];
            $limited = $limited || count($professionals) > 4;
            foreach (array_slice($professionals, 0, 4) as $professional) {
                $professionalId = (int) $professional['id'];
                $key = implode(':', ['a', $job['service_id'], $professionalId, $job['date']]);
                if (! array_key_exists($key, $cache)) {
                    $calls += 1;
                    abort_if($calls > 24, 422, 'Consulta de grupo excedeu o limite; divida as solicitações.');
                    $cache[$key] = $this->get($request, $conversation, 'availability', ['service_id' => $job['service_id'], 'professional_id' => $professionalId, 'date' => $job['date']]);
                }
                $availability = $cache[$key];
                $duration = (int) data_get($availability, 'quote.duration_minutes');
                $price = data_get($availability, 'quote.price');
                if ($duration < 1 || $duration > 480 || ! is_numeric($price) || $price < 0) {
                    continue;
                }
                $slots = $availability['data'] ?? [];
                $limited = $limited || count($slots) > 40;
                foreach (array_slice($slots, 0, 40) as $slot) {
                    $start = CarbonImmutable::parse($slot['starts_at']);
                    if ($start->isPast()) {
                        continue;
                    }
                    $choices[] = $job + [
                        'professional_id' => $professionalId, 'professional_name' => $professional['name'],
                        'starts_at' => $start->toIso8601String(), 'start' => $start->timestamp, 'end' => $start->addMinutes($duration)->timestamp,
                        'expected_duration' => $duration, 'expected_price' => (string) $price,
                    ];
                }
            }
            usort($choices, fn (array $a, array $b) => $a['start'] <=> $b['start']);
            $candidates[] = $choices;
        }
        $search = $this->planner->combine($candidates, $input['relationship']);
        $offers = array_map(fn (array $items) => ['id' => (string) Str::uuid(), 'items' => $items], $search['plans']);
        $result = DB::transaction(function () use ($request, $conversation, $state, $offers, $limited, $search, $input) {
            $locked = $this->lock($conversation);
            $this->authorizeGroup($request, $locked);
            $current = $this->stateOf($locked);
            abort_unless($current['version'] === $state['version'] && $current['group']['status'] === 'awaiting_human', 409);
            $current['group']['planning'] = ['offers' => $offers, 'expires_at' => now()->addMinutes(5)->toISOString(),
                'limited' => $limited || $search['limited'], 'relationship' => $input['relationship']];
            $this->save($locked, $current);

            return $this->publicState($current);
        });

        return response()->json(['data' => $result]);
    }

    public function release(Request $request, Conversation $conversation, ServicesAutomationPolicy $automation, OutboundIntentService $outbound, ConversationHandoffService $handoff): JsonResponse
    {
        $this->authorizeGroup($request, $conversation);
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'offer_id' => ['required', 'uuid'],
            'identity_authorized' => ['accepted'],
        ]);
        // Independent PR: the conversational consumer must be deployed first.
        abort_unless(class_exists(GuidedGroupCustomerFlow::class), 409, 'Atualize o motor de confirmação do grupo.');
        $flow = app(GuidedGroupCustomerFlow::class);
        abort_unless($flow::enabled($conversation), 403);

        return DB::transaction(function () use ($request, $conversation, $input, $automation, $outbound, $handoff, $flow) {
            $locked = $this->lock($conversation);
            $this->authorizeGroup($request, $locked);
            abort_unless($flow::enabled($locked) && $automation->engine($locked) === ServicesAutomationPolicy::ENGINE_TRADITIONAL
                && $automation->traditionalEnabled($locked), 409);
            $state = $this->stateOf($locked);
            abort_unless($state['version'] === (int) $input['expected_version'] && $state['group']['status'] === 'awaiting_human', 409);
            $planning = $state['group']['planning'] ?? [];
            abort_unless(filled($planning['expires_at'] ?? null) && CarbonImmutable::parse($planning['expires_at'])->isFuture(), 409, 'Oferta expirada.');
            $offer = collect($planning['offers'] ?? [])->firstWhere('id', $input['offer_id']);
            abort_unless($offer && $flow->currentIdentity($locked, $state['group']['requests']), 409, 'Revise os vínculos.');
            // Cloud API requires an active conversation window; never bypass template policy.
            abort_if($locked->whatsappInstance?->isCloudApiProvider()
                && ! $locked->messages()->where('direction', 'inbound')->where('received_at', '>=', now()->subHours(23))->exists(), 409, 'Janela de mensagem encerrada.');
            $offer['code'] = strtoupper(bin2hex(random_bytes(4)));
            $offer['expires_at'] = $planning['expires_at'];
            $offer['released_by'] = $request->user()->id;
            $state['group']['customer_offer'] = $offer;
            $state['group']['status'] = 'customer_offer';
            $state['stage'] = 'group_intake';
            $state['handoff'] = false;
            $state['updated_at'] = now()->toISOString();
            $state['last_message_id'] = max((int) ($state['last_message_id'] ?? 0), (int) $locked->messages()->where('direction', 'inbound')->max('id'));
            $locked->forceFill(['requires_human' => false, 'bot_enabled' => true, 'assigned_user_id' => null, 'assigned_at' => null, 'status' => 'waiting']);
            $this->save($locked, $state);
            $event = $locked->events()->create(['organization_id' => $locked->organization_id, 'department_id' => $locked->current_department_id,
                'user_id' => $request->user()->id, 'event_type' => 'conversation.automation_resumed',
                'description' => 'Oferta de grupo revisada e liberada para confirmação pelo cliente.', 'metadata' => ['offer_id' => $offer['id']]]);
            $handoff->recordAutomationResumed($locked, 'group_customer_confirmation', $event);
            $message = $outbound->createSystemText($locked, $flow->offerText($offer, $locked->organization->timezone ?: 'America/Sao_Paulo'),
                OutboundMessageSource::Automation, OutboundMessagePurpose::Conversation, ['source' => 'guided_group_offer'],
                idempotencyKey: 'guided-group-offer:'.$offer['id']);
            if ($message->status === 'pending') {
                $outbound->request($message);
            }

            return response()->json(['data' => ['status' => 'customer_offer', 'message_id' => $message->id]]);
        }, 3);
    }

    public function confirm(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeGroup($request, $conversation);
        $input = $request->validate([
            'expected_version' => ['required', 'integer', 'min:0'],
            'offer_id' => ['required', 'uuid'],
            'customer_confirmed' => ['accepted'],
        ]);
        // Persist the immutable attempt before any remote write. An ambiguous result never allows a different key.
        $attempt = DB::transaction(function () use ($request, $conversation, $input) {
            $locked = $this->lock($conversation);
            $this->authorizeGroup($request, $locked);
            $state = $this->stateOf($locked);
            $attempt = $state['group']['booking_attempt'] ?? null;
            if ($attempt !== null) {
                abort_unless($attempt['offer_id'] === $input['offer_id'], 409, 'Concilie a operação anterior antes de criar outra.');
                abort_unless($state['version'] === (int) $input['expected_version'] || $state['group']['status'] === 'confirmed', 409);

                return $attempt;
            }
            abort_unless($state['version'] === (int) $input['expected_version'] && $state['group']['status'] === 'awaiting_human', 409);
            $planning = $state['group']['planning'] ?? [];
            abort_unless(filled($planning['expires_at'] ?? null) && CarbonImmutable::parse($planning['expires_at'])->isFuture(), 409, 'Oferta expirada. Consulte novamente.');
            $offer = collect($planning['offers'] ?? [])->firstWhere('id', $input['offer_id']);
            abort_unless($offer, 409);
            foreach ($state['group']['requests'] as $entry) {
                $this->verifiedCustomer($locked, $entry);
            }
            $actor = $request->user();
            $payload = ['confirmed' => true, 'conversation_id' => (string) $locked->id, 'contact_id' => (string) $locked->contact_id,
                'actor' => ['id' => (string) $actor->id, 'name' => $actor->name, 'role' => $actor->role],
                'items' => array_map(fn (array $item) => array_intersect_key($item, array_flip(['customer_id', 'service_id', 'professional_id', 'starts_at', 'expected_price', 'expected_duration', 'beneficiary_name'])), $offer['items'])];
            $attempt = ['offer_id' => $offer['id'], 'key' => 'group:'.hash('sha256', $locked->organization_id.':'.$locked->id.':'.$offer['id']),
                'payload' => $payload, 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toISOString(), 'result' => null];
            $state['group']['booking_attempt'] = $attempt;
            $state['group']['status'] = 'booking_pending';
            $this->save($locked, $state);

            return $attempt;
        });
        if ($attempt['result'] !== null) {
            return response()->json(['data' => $attempt['result']]);
        }
        try {
            $remote = $this->erpro->post($conversation->organization, $request->user(), 'appointment-groups', $attempt['payload'], $attempt['key']);
        } catch (SchedulingIntegrationException $exception) {
            return response()->json(['message' => 'Operação ainda não conciliada. Não crie outra reserva; repita a mesma confirmação ou solicite revisão.', 'status' => 'booking_pending'], 409);
        }

        return $this->finalize($conversation, $attempt, $remote['data'] ?? []);
    }

    public function reconcile(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeGroup($request, $conversation);
        $input = $request->validate(['expected_version' => ['required', 'integer', 'min:0']]);
        $state = $this->stateOf($conversation);
        abort_unless($state['version'] === (int) $input['expected_version'] && $state['group']['status'] === 'booking_pending', 409);
        $attempt = $state['group']['booking_attempt'];
        $remote = $this->get($request, $conversation, 'appointment-groups/'.rawurlencode($attempt['key']), []);
        if (data_get($remote, 'meta.state') === 'not_found') {
            // A snapshot of absence is not permission to create another operation.
            return response()->json(['data' => ['status' => 'booking_pending', 'remote_state' => 'not_found']]);
        }
        abort_unless(data_get($remote, 'meta.state') === 'committed', 502, 'Resultado não conciliado.');

        return $this->finalize($conversation, $attempt, $remote['data'] ?? []);
    }

    private function finalize(Conversation $conversation, array $attempt, array $appointments): JsonResponse
    {
        abort_unless(is_array($appointments) && count($appointments) === count($attempt['payload']['items']), 502, 'Resultado incompleto; concilie a operação.');
        abort_unless(array_is_list($appointments), 502, 'Resultado divergente; concilie a operação.');
        $result = [];
        foreach ($appointments as $index => $appointment) {
            $item = $attempt['payload']['items'][$index];
            abort_unless(filled($appointment['id'] ?? null) && (string) ($appointment['customer_id'] ?? '') === (string) $item['customer_id']
                && ($appointment['beneficiary_name'] ?? null) === ($item['beneficiary_name'] ?? null)
                && (string) data_get($appointment, 'service.id') === (string) $item['service_id']
                && (string) data_get($appointment, 'professional.id') === (string) $item['professional_id']
                && in_array($appointment['status'] ?? '', ['agendado', 'confirmado'], true)
                && filled($appointment['starts_at'] ?? null) && CarbonImmutable::parse($appointment['starts_at'])->equalTo(CarbonImmutable::parse($item['starts_at'])), 502, 'Resultado divergente; concilie a operação.');
            $result[] = ['id' => (string) $appointment['id'], 'status' => $appointment['status'] ?? null, 'starts_at' => $appointment['starts_at'] ?? null];
            if (isset($item['beneficiary_name'])) {
                $result[array_key_last($result)]['beneficiary_name'] = $item['beneficiary_name'];
            }
        }

        abort_unless(count(array_unique(array_column($result, 'id'))) === count($result), 502, 'Resultado duplicado; concilie a operação.');

        DB::transaction(function () use ($conversation, $attempt, $result) {
            $locked = $this->lock($conversation);
            $state = $this->stateOf($locked);
            abort_unless(data_get($state, 'group.booking_attempt.key') === $attempt['key'], 409);
            if ($state['group']['status'] === 'confirmed') {
                return;
            }
            $state['group']['booking_attempt']['result'] = $result;
            $state['group']['status'] = 'confirmed';
            $this->save($locked, $state);
            ConversationEvent::create(['organization_id' => $locked->organization_id, 'conversation_id' => $locked->id,
                'department_id' => $locked->current_department_id, 'user_id' => $attempt['confirmed_by'], 'event_type' => 'appointment.group_confirmed',
                'description' => 'Agendamentos do grupo registrados no ERPRO.', 'metadata' => ['appointment_ids' => array_column($result, 'id')]]);
        });

        return response()->json(['data' => $result]);
    }

    private function authorizeGroup(Request $request, Conversation $conversation): void
    {
        abort_unless($request->user() && $this->access->enabled($request->user(), $conversation)
            && $this->permissions->canReply($request->user(), $conversation), 403);
        abort_unless((bool) $conversation->requires_human || $conversation->assigned_user_id !== null, 409);
        abort_unless(data_get($conversation->organization->settings, 'services_automation.group_booking_enabled') === true, 403);
    }

    private function stateOf(Conversation $conversation): array
    {
        $state = (array) data_get($conversation->metadata, 'guided_scheduling', []);
        abort_unless(isset($state['version']) && in_array(data_get($state, 'group.status'), ['awaiting_human', 'booking_pending', 'confirmed'], true), 409);

        return $state;
    }

    private function publicState(array $state): array
    {
        return ['version' => $state['version'], 'status' => $state['group']['status'], 'requests' => $state['group']['requests'],
            'relationship' => $state['group']['time_relationship'] ?? null, 'planning' => $state['group']['planning'] ?? null, 'pending_offer_id' => data_get($state, 'group.booking_attempt.offer_id'),
            'result' => data_get($state, 'group.booking_attempt.result')];
    }

    private function verifiedCustomer(Conversation $conversation, array $entry): int
    {
        $id = (int) data_get($entry, 'identity.customer_id');
        abort_unless($id > 0 && data_get($entry, 'identity.status') === 'operator_verified', 422, 'Valide todos os beneficiários antes de consultar.');
        $links = ExternalReference::query()->where(['organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer'])->get();
        if (data_get($entry, 'identity.mode') === 'requester_beneficiary') {
            abort_unless(app(GuidedGroupCustomerFlow::class)->currentIdentity($conversation, [$entry]), 409, 'Revise o vínculo do beneficiário com o solicitante.');
        } elseif (data_get($entry, 'beneficiary.type') === 'self') {
            abort_unless($links->count() === 1 && (int) $links->first()->external_id === $id, 409, 'O vínculo do solicitante mudou.');
        } else {
            abort_if($links->contains(fn ($link) => (int) $link->external_id === $id), 409, 'O vínculo do beneficiário precisa ser distinto.');
        }

        return $id;
    }

    private function get(Request $request, Conversation $conversation, string $path, array $query): array
    {
        try {
            return $this->erpro->get($conversation->organization, $request->user(), $path, $query);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage());
        }
    }

    private function lock(Conversation $conversation): Conversation
    {
        return Conversation::query()->where('organization_id', $conversation->organization_id)->lockForUpdate()->findOrFail($conversation->id);
    }

    private function save(Conversation $conversation, array &$state): void
    {
        $state['version'] = (int) $state['version'] + 1;
        $metadata = $conversation->metadata;
        $metadata['guided_scheduling'] = $state;
        $conversation->update(['metadata' => $metadata]);
    }
}
