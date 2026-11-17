<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\ExternalReference;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

final class ConversationSchedulingController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ErproSchedulingClient $erpro,
        private readonly OutboundIntentService $outboundIntents,
    ) {}

    public function state(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $link = $this->customerLink($conversation);
        if (! $link) {
            return response()->json(['data' => ['linked' => false, 'customer' => null, 'appointments' => []]]);
        }
        $remote = $this->call(fn () => $this->erpro->get($conversation->organization, $request->user(), 'customers/'.$link->external_id.'/appointments'));

        return response()->json(['data' => [
            'linked' => true,
            'customer' => array_merge(['id' => $link->external_id], (array) ($link->metadata ?? [])),
            'appointments' => $remote['data'] ?? [],
        ]]);
    }

    public function services(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);

        return response()->json($this->call(fn () => $this->erpro->get($conversation->organization, $request->user(), 'services')));
    }

    public function professionals(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate(['service_id' => ['required', 'integer']]);

        return response()->json($this->call(fn () => $this->erpro->get($conversation->organization, $request->user(), 'professionals', $data)));
    }

    public function availability(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate([
            'service_id' => ['required', 'integer'], 'professional_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'appointment_id' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->get($conversation->organization, $request->user(), 'availability', $data)));
    }

    public function searchCustomers(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate(['q' => ['required', 'string', 'min:3', 'max:150']]);

        return response()->json($this->call(fn () => $this->erpro->get($conversation->organization, $request->user(), 'customers/search', $data)));
    }

    public function createCustomer(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'], 'document' => ['nullable', 'string', 'max:30'],
            'confirmed' => ['accepted'],
        ]);
        unset($data['confirmed']);
        $remote = $this->call(fn () => $this->erpro->post($conversation->organization, $request->user(), 'customers', $data));
        $this->persistCustomerLink($conversation, (array) $remote['data'], $request);

        return response()->json($remote, 201);
    }

    public function linkCustomer(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate([
            'id' => ['required', 'string', 'max:191'],
        ]);
        $remote = $this->call(fn () => $this->erpro->get(
            $conversation->organization,
            $request->user(),
            'customers/'.rawurlencode($data['id'])
        ));
        $customer = (array) $remote['data'];
        $this->persistCustomerLink($conversation, $customer, $request);

        return response()->json(['data' => ['linked' => true, 'customer' => $customer]]);
    }

    public function createAppointment(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $link = $this->customerLink($conversation);
        abort_unless($link, 422, 'Vincule um cliente do ERPRO antes de agendar.');
        $data = $request->validate([
            'service_id' => ['required', 'integer'], 'professional_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'], 'idempotency_key' => ['required', 'uuid'],
        ]);
        $key = $data['idempotency_key'];
        unset($data['idempotency_key']);
        $data += [
            'customer_id' => $link->external_id,
            'conversation_id' => (string) $conversation->id,
            'contact_id' => (string) $conversation->contact_id,
            'actor' => ['id' => (string) $request->user()->id, 'name' => $request->user()->name, 'role' => $request->user()->role],
        ];
        $remote = $this->call(fn () => $this->erpro->post($conversation->organization, $request->user(), 'appointments', $data, $key));
        $appointment = (array) $remote['data'];
        $description = sprintf('%s · %s · %s', data_get($appointment, 'service.name'), data_get($appointment, 'starts_at'), data_get($appointment, 'professional.name'));
        ConversationEvent::query()->firstOrCreate([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'event_type' => 'appointment.created',
            'description' => $description,
        ], [
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()->id,
            'metadata' => ['appointment_id' => $appointment['id'] ?? null, 'source' => 'felitalk'],
        ]);
        $remote['data']['confirmation_message'] = $this->confirmationMessage($conversation, $appointment, $data['starts_at']);
        if (in_array((int) $conversation->organization_id, config('mobile.pilot_organization_ids', []), true)
            && $conversation->whatsappInstance?->is_active) {
            $message = $this->outboundIntents->createSystemText(
                $conversation,
                $remote['data']['confirmation_message'],
                OutboundMessageSource::Automation,
                OutboundMessagePurpose::Transactional,
                ['source' => 'erpro_appointment', 'event_type' => 'appointment.confirmed', 'appointment_id' => $appointment['id']],
                idempotencyKey: 'erpro-appointment-confirmation:'.$conversation->organization_id.':'.$appointment['id'],
            );
            try {
                if ($message->status === 'pending') {
                    $this->outboundIntents->request($message);
                }
                $remote['data']['confirmation_delivery'] = $message->fresh()->status;
            } catch (Throwable $exception) {
                Log::error('scheduling.confirmation_send_failed', [
                    'organization_id' => $conversation->organization_id,
                    'appointment_id' => $appointment['id'],
                    'message_id' => $message->id,
                    'exception' => $exception::class,
                ]);
                $remote['data']['confirmation_delivery'] = 'failed';
            }
        }

        return response()->json($remote, ($remote['meta']['idempotent_replay'] ?? false) ? 200 : 201);
    }

    public function updateAppointment(Request $request, Conversation $conversation, string $appointment): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $link = $this->customerLink($conversation);
        abort_unless($link, 422, 'Vincule um cliente do ERPRO antes de alterar o agendamento.');
        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'professional_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
        ]);
        $data += [
            'customer_id' => $link->external_id,
            'actor' => [
                'id' => (string) $request->user()->id,
                'name' => $request->user()->name,
                'role' => $request->user()->role,
            ],
        ];
        $remote = $this->call(fn () => $this->erpro->patch(
            $conversation->organization,
            $request->user(),
            'appointments/'.rawurlencode($appointment),
            $data
        ));
        $updated = (array) $remote['data'];
        ConversationEvent::create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $request->user()->id,
            'event_type' => 'appointment.updated',
            'description' => sprintf(
                '%s · %s · %s',
                data_get($updated, 'service.name'),
                data_get($updated, 'starts_at'),
                data_get($updated, 'professional.name')
            ),
            'metadata' => ['appointment_id' => $updated['id'] ?? $appointment, 'source' => 'felitalk'],
        ]);

        return response()->json($remote);
    }

    public function sso(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorizeConversation($request, $conversation);
        $data = $request->validate(['target' => ['nullable', Rule::in(['/scheduling', '/scheduling/services', '/scheduling/professionals'])]]);
        $remote = $this->call(fn () => $this->erpro->post($conversation->organization, $request->user(), 'sso-tickets', [
            'target' => $data['target'] ?? '/scheduling',
            'user' => ['id' => (string) $request->user()->id, 'name' => $request->user()->name,
                'email' => $request->user()->email, 'role' => $request->user()->role],
        ]));

        return response()->json($remote, 201);
    }

    private function authorizeConversation(Request $request, Conversation $conversation): void
    {
        $conversation->loadMissing(['organization.license', 'contact']);
        abort_unless($request->user() && $this->access->enabled($request->user(), $conversation), 403);
    }

    private function customerLink(Conversation $conversation): ?ExternalReference
    {
        if (! $conversation->contact_id) {
            return null;
        }

        return ExternalReference::query()->where([
            'organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
            'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
        ])->first();
    }

    private function persistCustomerLink(Conversation $conversation, array $customer, Request $request): void
    {
        abort_unless($conversation->contact_id, 422);
        DB::transaction(function () use ($conversation, $customer, $request) {
            $source = ExternalReference::query()->where([
                'organization_id' => $conversation->organization_id, 'system' => 'erpro',
                'resource_type' => 'customer', 'external_id' => (string) $customer['id'],
            ])->lockForUpdate()->first();
            abort_if($source && ((int) $source->entity_id !== (int) $conversation->contact_id || $source->entity_type !== Contact::class), 409, 'Este cliente ERPRO já está vinculado a outro contato.');

            $current = ExternalReference::query()->where([
                'organization_id' => $conversation->organization_id, 'entity_type' => Contact::class,
                'entity_id' => $conversation->contact_id, 'system' => 'erpro', 'resource_type' => 'customer',
            ])->lockForUpdate()->first();
            $changed = ! $current || $current->external_id !== (string) $customer['id'];
            $metadata = [
                'name' => $customer['name'] ?? null,
                'phone' => $customer['phone'] ?? null,
                'email' => $customer['email'] ?? null,
                'linked_by_user_id' => $request->user()->id,
            ];

            if ($current && $current->external_id !== (string) $customer['id']) {
                $current->delete();
                $current = null;
            }

            if ($source) {
                $source->update(['metadata' => $metadata]);
            } elseif ($current) {
                $current->update(['metadata' => $metadata]);
            } else {
                ExternalReference::create([
                    'organization_id' => $conversation->organization_id,
                    'entity_type' => Contact::class,
                    'entity_id' => $conversation->contact_id,
                    'system' => 'erpro',
                    'resource_type' => 'customer',
                    'external_id' => (string) $customer['id'],
                    'metadata' => $metadata,
                ]);
            }

            if ($changed) {
                ConversationEvent::create([
                    'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
                    'department_id' => $conversation->current_department_id, 'user_id' => $request->user()->id,
                    'event_type' => 'customer.linked', 'description' => 'Contato vinculado ao cliente ERPRO '.($customer['name'] ?? ''),
                    'metadata' => ['customer_id' => (string) $customer['id'], 'source' => 'felitalk'],
                ]);
            }
        }, 3);
    }

    private function call(callable $operation): array
    {
        try {
            return $operation();
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage(), ['X-Scheduling-Error' => $exception->errorCode]);
        }
    }

    private function confirmationMessage(Conversation $conversation, array $appointment, string $requestedStartsAt): string
    {
        $name = $conversation->contact?->name ?: 'cliente';
        // ERPRO persists UTC while the selected slot carries the business-local offset.
        // It validates the exact instant, so preserve the selected wall time in the reply.
        $when = Carbon::parse($requestedStartsAt);

        $price = data_get($appointment, 'price');
        $priceText = is_numeric($price) ? ' Valor: R$ '.number_format((float) $price, 2, ',', '.').'.' : '';
        $address = trim((string) data_get($appointment, 'establishment_address'));
        $addressText = $address !== '' ? ' Endereço: '.$address.'.' : '';

        return "Olá, {$name}. Seu agendamento de ".data_get($appointment, 'service.name')
            .' foi confirmado para '.$when->format('d/m/Y').' às '.$when->format('H:i')
            .' com '.data_get($appointment, 'professional.name').'.'.$priceText.$addressText;
    }
}
