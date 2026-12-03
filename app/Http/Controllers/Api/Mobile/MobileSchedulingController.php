<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Http\Controllers\Controller;
use App\Models\ExternalReference;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Services\Mobile\ErproMobileIdentityProvisioner;
use App\Services\Scheduling\ErproSchedulingClient;
use App\Services\Scheduling\SchedulingAccess;
use App\Services\Scheduling\SchedulingIntegrationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

final class MobileSchedulingController extends Controller
{
    public function __construct(
        private readonly SchedulingAccess $access,
        private readonly ErproSchedulingClient $erpro,
        private readonly ErproMobileIdentityProvisioner $identityProvisioner,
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

    public function receipts(Request $request): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'status' => ['nullable', Rule::in(['expected', 'realized', 'pending', 'received', 'cancelled', 'refunded'])],
            'professional_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/receipts', [...$data, ...$this->managementActor($user)])));
    }

    public function managedProfessionals(Request $request): JsonResponse
    {
        $user = $this->manager($request);

        $actorData = $this->managementActor($user);
        if ($user->isAdmin()) {
            $reference = ExternalReference::query()->where([
                'organization_id' => $user->organization_id, 'entity_type' => User::class,
                'entity_id' => $user->id, 'system' => 'erpro', 'resource_type' => 'user',
            ])->first();
            $actorData['actor_erpro_id'] = $reference?->external_id;
        }
        $remote = $this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/professionals', $actorData));
        $remote['can_manage_roles'] = $user->isAdmin() && ($remote['supports_access_roles'] ?? false) === true;
        $remote['can_edit_access_profile'] = $user->isAdmin() && ($remote['can_edit_access_profile'] ?? false) === true;

        return response()->json($remote);
    }

    public function createManagedProfessional(Request $request): JsonResponse
    {
        $user = $this->manager($request);
        $payload = $this->professionalPayload($request);

        return response()->json($this->writeManagedProfessional($user, $payload), 201);
    }

    public function updateManagedProfessional(Request $request, string $professional): JsonResponse
    {
        $user = $this->manager($request);
        $payload = $this->professionalPayload($request, true);

        return response()->json($this->writeManagedProfessional($user, $payload, $professional));
    }

    public function putProfessionalSchedule(Request $request, string $professional, string $weekday): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'slot_interval_min' => ['required', Rule::in([5, 10, 15, 20, 30, 45, 60])],
            'break_start' => ['nullable', 'date_format:H:i', 'required_with:break_end'],
            'break_end' => ['nullable', 'date_format:H:i', 'required_with:break_start'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->put($user->organization, $user,
            'management/professionals/'.rawurlencode($professional).'/schedules/'.rawurlencode($weekday),
            [...$data, ...$this->managementActor($user)])));
    }

    public function deleteProfessionalSchedule(Request $request, string $professional, string $weekday): JsonResponse
    {
        $user = $this->manager($request);

        return response()->json($this->call(fn () => $this->erpro->delete($user->organization, $user,
            'management/professionals/'.rawurlencode($professional).'/schedules/'.rawurlencode($weekday),
            $this->managementActor($user))));
    }

    public function createProfessionalBlock(Request $request, string $professional): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'date_format:H:i', 'required_with:end_time'],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:start_time'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json($this->call(fn () => $this->erpro->post($user->organization, $user,
            'management/professionals/'.rawurlencode($professional).'/blocks',
            [...$data, ...$this->managementActor($user)])), 201);
    }

    public function deleteProfessionalBlock(Request $request, string $professional, string $block): JsonResponse
    {
        $user = $this->manager($request);

        return response()->json($this->call(fn () => $this->erpro->delete($user->organization, $user,
            'management/professionals/'.rawurlencode($professional).'/blocks/'.rawurlencode($block),
            $this->managementActor($user))));
    }

    public function reminderSettings(Request $request): JsonResponse
    {
        $user = $this->manager($request);

        return response()->json($this->call(fn () => $this->erpro->get($user->organization, $user,
            'management/reminder-settings', $this->managementActor($user))));
    }

    public function updateReminderSettings(Request $request): JsonResponse
    {
        $user = $this->manager($request);
        $data = $request->validate([
            'd1_enabled' => ['required', 'boolean'], 'd1_time' => ['required', 'date_format:H:i'],
            'same_day_enabled' => ['required', 'boolean'],
            'same_day_lead_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'channel' => ['required', Rule::in(['whatsapp'])],
        ]);

        return response()->json($this->call(fn () => $this->erpro->patch($user->organization, $user,
            'management/reminder-settings', [...$data, ...$this->managementActor($user)])));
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
        abort_unless(config('mobile.infinitepay_new_operations_enabled'), 404);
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
        abort_unless(config('mobile.infinitepay_new_operations_enabled'), 404);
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

    private function professionalPayload(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'specialty' => ['nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
            'service_ids' => ['sometimes', 'array'],
            'service_ids.*' => ['integer', 'distinct'],
            'access' => ['sometimes', 'array:enabled,scope,send_invitation,role,update_identity'],
            'access.enabled' => ['required_with:access', 'boolean'],
            'access.scope' => ['required_if:access.enabled,true', Rule::in(['all_departments'])],
            'access.send_invitation' => ['sometimes', 'boolean'],
            'access.update_identity' => ['sometimes', 'boolean'],
            'access.role' => ['sometimes', 'required', Rule::in([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ATTENDANT])],
        ]);
    }

    private function writeManagedProfessional(User $actor, array $payload, ?string $professional = null): array
    {
        $access = $payload['access'] ?? null;
        $role = $access['role'] ?? null;
        $updateIdentity = (bool) ($access['update_identity'] ?? false);
        abort_if($updateIdentity && $professional === null, 422);
        $write = function () use ($actor, $payload, $access, $role, $professional, $updateIdentity): array {
            $actorData = $this->managementActor($actor);
            if ($role !== null || $updateIdentity) {
                $actor->refresh();
                abort_unless($actor->is_active && $actor->isAdmin() && $actor->is_platform_admin !== true, 403);
                abort_unless(($access['enabled'] ?? false), 422);
                $actorReference = ExternalReference::query()->where([
                    'organization_id' => $actor->organization_id, 'entity_type' => User::class,
                    'entity_id' => $actor->id, 'system' => 'erpro', 'resource_type' => 'user',
                ])->first();
                $actorData = [...$this->managementActor($actor), 'actor_erpro_id' => $actorReference?->external_id];

                // Verify the downstream contract and reject protected targets before mutation.
                $inventory = $this->call(fn () => $this->erpro->get($actor->organization, $actor,
                    'management/professionals', $actorData));
                abort_unless(($inventory['supports_access_roles'] ?? false) === true, 409,
                    'O ERPRO precisa ser atualizado para gerenciar perfis.');
                if ($updateIdentity) {
                    abort_unless(($inventory['can_edit_access_profile'] ?? false) === true && $actorReference, 403,
                        'A alteração da conta exige acesso ERPRO e backend atualizado.');
                }
                if ($professional !== null) {
                    $record = collect($inventory['data'] ?? [])->first(fn ($row) => (string) data_get($row, 'id') === $professional);
                    abort_unless($record, 404);
                    $externalId = data_get($record, 'access.user.id');
                    if ($externalId !== null) {
                        $reference = ExternalReference::query()->where([
                            'organization_id' => $actor->organization_id, 'entity_type' => User::class,
                            'system' => 'erpro', 'resource_type' => 'user', 'external_id' => (string) $externalId,
                        ])->first();
                        if ($reference) {
                            $target = User::query()->where('organization_id', $actor->organization_id)->findOrFail($reference->entity_id);
                            abort_if(($role !== null && $target->id === $actor->id) || $target->is_platform_admin || $target->is_active !== true, 403,
                                'Não é possível alterar o perfil desta conta.');
                        }
                    }
                }
            }
            $remote = $this->call(fn () => $professional === null
                ? $this->erpro->post($actor->organization, $actor, 'management/professionals', [...$payload, ...$actorData])
                : $this->erpro->patch($actor->organization, $actor, 'management/professionals/'.rawurlencode($professional), [...$payload, ...$actorData]));
            if ($role !== null) {
                abort_unless(data_get($remote, 'data.access.user.role') === $role
                    && data_get($remote, 'data.access.user.role_source') === 'felitalk', 502,
                    'O ERPRO não confirmou o perfil solicitado.');
            }
            $this->provisionProfessionalAccess($actor, $remote, $access);

            return $remote;
        };
        if ($role === null && $updateIdentity === false) {
            return $write();
        }
        abort_unless($actor->isAdmin(), 403);

        // Serialize privilege edits from this tenant; never allow self-demotion.
        return DB::transaction(function () use ($actor, $write) {
            Organization::query()->whereKey($actor->organization_id)->lockForUpdate()->firstOrFail();

            return $write();
        });
    }

    private function provisionProfessionalAccess(User $actor, array &$remote, ?array $access): void
    {
        if (empty($access['enabled'])) {
            return;
        }

        $identity = data_get($remote, 'data.access.user');
        abort_unless(is_array($identity), 502, 'O ERPRO não retornou a identidade do profissional.');
        $user = $this->identityProvisioner->provision($actor->organization, $identity);
        $this->identityProvisioner->grantConversationAccess($user, $access);
        data_set($remote, 'data.access.conversation_scope', 'all_departments');
        if (isset($access['role']) || ($access['update_identity'] ?? false)) {
            PlatformAuditLog::query()->create([
                'organization_id' => $actor->organization_id,
                'actor_id' => $actor->id,
                'target_user_id' => $user->id,
                'action' => isset($access['role']) ? 'mobile.professional.role_changed' : 'mobile.professional.identity_updated',
                'route' => request()->route()?->getName(),
                'ip_address' => request()->ip(),
                'metadata' => ['role' => $user->role, 'surface' => 'mobile'],
            ]);
        }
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
