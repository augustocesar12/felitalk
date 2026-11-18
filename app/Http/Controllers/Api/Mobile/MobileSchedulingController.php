<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ExternalReference;
use App\Models\User;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

final class MobileSchedulingController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ErproSchedulingClient $erpro,
    ) {}

    public function appointments(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'include_cancelled' => ['sometimes', 'boolean'],
        ]);

        try {
            $remote = $this->erpro->get($user->organization, $user, 'appointments', $data);
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage(), ['X-Scheduling-Error' => $exception->errorCode]);
        }

        return response()->json($remote);
    }

    public function professionals(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user, 'professionals')));
    }

    public function services(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user, 'services')));
    }

    public function managedServices(Request $request): JsonResponse
    {
        $user = $this->manager($request);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/services', $this->managementActor($user))));
    }

    public function createManagedService(Request $request): JsonResponse
    {
        $user = $this->manager($request);
        $data = $this->servicePayload($request);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'management/services', [...$data, ...$this->managementActor($user)])), 201);
    }

    public function updateManagedService(Request $request, string $service): JsonResponse
    {
        $user = $this->manager($request);
        $data = $this->servicePayload($request);

        return response()->json($this->call(fn () => $this->erpro->patch($user->organization, $user,
            'management/services/'.rawurlencode($service), [...$data, ...$this->managementActor($user)])));
    }

    public function financialSummary(Request $request): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/financial-summary', [...$data, ...$this->managementActor($user)])));
    }

    public function financialAccounts(Request $request): JsonResponse
    {
        $user = $this->manager($request);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/accounts', $this->managementActor($user))));
    }

    public function recordManualPayment(Request $request, string $appointment): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'method' => ['required', Rule::in(['cash', 'card'])],
            'account_id' => ['required', 'integer'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'appointments/'.rawurlencode($appointment).'/manual-payment',
            [...$data, ...$this->managementActor($user), 'erpro_user_id' => $this->erproUserId($user)])), 201);
    }

    public function startInfiniteTapPoc(Request $request, string $appointment): JsonResponse
    {
        $this->infiniteTapPocOrganization($request);
        $user = $this->manager($request);
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(['credit', 'debit'])],
            'installments' => ['required', 'integer', 'between:1,12'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'appointments/'.rawurlencode($appointment).'/infinite-tap/attempts',
            [...$data, ...$this->managementActor($user), 'erpro_user_id' => $this->erproUserId($user)])), 201);
    }

    public function startInfiniteCheckoutPoc(Request $request, string $appointment): JsonResponse
    {
        $this->infiniteTapPocOrganization($request);
        $user = $this->manager($request);
        $data = $request->validate(['account_id' => ['required', 'integer']]);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'appointments/'.rawurlencode($appointment).'/infinite-checkout/attempts',
            [...$data, ...$this->managementActor($user), 'erpro_user_id' => $this->erproUserId($user)])), 201);
    }

    public function returnInfiniteTapPoc(Request $request, string $orderId): JsonResponse
    {
        $this->infiniteTapPocOrganization($request);
        $user = $this->manager($request);
        $data = $request->validate([
            'order_id' => ['required', 'uuid'],
            'handle' => ['required', 'string', 'max:100'],
            'merchant_document' => ['required', 'string', 'max:30'],
            'nsu' => ['nullable', 'string', 'max:100'],
            'aut' => ['nullable', 'string', 'max:100'],
            'card_brand' => ['nullable', 'string', 'max:50'],
            'warning' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['cancelled', 'error'])],
        ]);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'infinite-tap/attempts/'.rawurlencode($orderId).'/return',
            [...$data, ...$this->managementActor($user), 'erpro_user_id' => $this->erproUserId($user)])));
    }

    private function erproUserId(User $user): int
    {
        $reference = ExternalReference::query()->where([
            'organization_id' => $user->organization_id,
            'entity_type' => User::class, 'entity_id' => $user->id,
            'system' => 'erpro', 'resource_type' => 'user',
        ])->first();
        abort_unless($reference && filter_var($reference->external_id, FILTER_VALIDATE_INT), 403,
            'Entre com a conta ERPRO para usar este recurso.');

        return (int) $reference->external_id;
    }

    private function infiniteTapPocOrganization(Request $request): void
    {
        $organizationId = (int) config('mobile.infinite_tap_poc_organization_id', 0);
        abort_unless($organizationId > 0 && (int) $request->user()?->organization_id === $organizationId, 404);
    }

    private function manager(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user)
            && in_array($user->role, [User::ROLE_ADMIN, User::ROLE_MANAGER], true), 403);

        return $user;
    }

    private function managementActor(User $user): array
    {
        return ['actor_id' => (string) $user->id, 'actor_role' => $user->role];
    }

    private function servicePayload(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_min' => ['required', 'integer', 'min:5', 'max:480'],
            'price' => ['required', 'numeric', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
            'professional_ids' => ['sometimes', 'array'],
            'professional_ids.*' => ['integer', 'distinct'],
        ]);
    }

    public function searchCustomers(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate(['q' => ['required', 'string', 'min:3', 'max:150']]);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user, 'customers/search', $data)));
    }

    public function createCustomer(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->post(
            $user->organization, $user, 'customers', $data
        )), 201);
    }

    public function createAppointment(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'client_name' => ['nullable', 'string', 'max:150'],
            'service_id' => ['required', 'integer'],
            'professional_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,100}$/'],
        ]);
        $key = $data['idempotency_key'];
        unset($data['idempotency_key']);
        $data['actor'] = $this->actor($user);

        $remote = $this->call(fn () => $this->erpro->post($user->organization, $user, 'appointments', $data, $key));
        if (isset($data['customer_id'])
            && (string) data_get($remote, 'data.customer_id') !== (string) $data['customer_id']) {
            Log::error('scheduling.mobile_booking_customer_mismatch', [
                'organization_id' => $user->organization_id,
                'appointment_id' => data_get($remote, 'data.id'),
                'expected_customer_id' => $data['customer_id'],
                'returned_customer_id' => data_get($remote, 'data.customer_id'),
            ]);
            $remote['meta']['customer_mismatch'] = true;
        }

        return response()->json($remote);
    }

    public function availability(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'service_id' => ['required', 'integer'],
            'professional_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'appointment_id' => ['nullable', 'integer'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user, 'availability', $data)));
    }

    public function linkCustomer(Request $request, string $appointment): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate(['customer_id' => ['required', 'integer']]);
        $data['actor'] = $this->actor($user);

        return response()->json($this->call(fn () => $this->erpro->patch(
            $user->organization, $user, 'appointments/'.rawurlencode($appointment).'/customer', $data
        )));
    }

    public function reschedule(Request $request, string $appointment): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'customer_id' => ['nullable', 'integer'],
            'service_id' => ['required', 'integer'],
            'professional_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date'],
        ]);
        $data['actor'] = $this->actor($user);

        return response()->json($this->call(fn () => $this->erpro->patch($user->organization, $user, 'appointments/'.rawurlencode($appointment), $data)));
    }

    public function updateStatus(Request $request, string $appointment): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $this->access->enabledForOrganization($user), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmado', 'atendido', 'faltou', 'cancelado'])],
            'cancel_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $data['actor'] = $this->actor($user);

        return response()->json($this->call(fn () => $this->erpro->patch($user->organization, $user, 'appointments/'.rawurlencode($appointment).'/status', $data)));
    }

    private function actor(User $user): array
    {
        return ['id' => (string) $user->id, 'name' => $user->name, 'role' => $user->role];
    }

    private function call(callable $operation): array
    {
        try {
            return $operation();
        } catch (SchedulingIntegrationException $exception) {
            abort($exception->status, $exception->getMessage(), ['X-Scheduling-Error' => $exception->errorCode]);
        }
    }
}
