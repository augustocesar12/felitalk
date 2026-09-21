<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Organization;
use App\Models\PlatformProvisioningEvent;
use App\Models\PlatformRegistration;
use App\Services\Provisioning\ErproProvisioningSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PlatformProvisioningController extends Controller
{
    public function provision(Request $request, ErproProvisioningSignature $signature): JsonResponse
    {
        try { $signature->verify($request); } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'status' => 'rejected', 'retryable' => false, 'error_code' => $e->getMessage(), 'message' => 'A assinatura do provisionamento não pôde ser validada.'], 401);
        }
        $eventId = (string) $request->header('X-ERPRO-Event-Id');
        $hash = hash('sha256', $request->getContent());
        $existing = PlatformProvisioningEvent::query()->where('event_id', $eventId)->first();
        if ($existing) {
            if (! hash_equals($existing->payload_hash, $hash)) return response()->json(['success' => false, 'status' => 'rejected', 'retryable' => false, 'error_code' => 'REPLAY_MISMATCH'], 409);
            return response()->json($existing->response, $existing->status === 'completed' ? 200 : 422);
        }
        $data = $request->validate([
            'schema_version' => ['required', 'integer', 'in:1'], 'event_type' => ['required', 'in:application.register,tenant.provision'],
            'application.uuid' => ['required', 'uuid'], 'application.slug' => ['required', 'in:felitalk'],
        ]);
        $event = PlatformProvisioningEvent::query()->create(['event_id' => $eventId, 'event_type' => $data['event_type'], 'payload_hash' => $hash]);
        try {
            $response = $data['event_type'] === 'application.register' ? $this->registerApplication($request) : $this->provisionTenant($request);
            $event->update(['status' => 'completed', 'response' => $response, 'processed_at' => now()]);
            return response()->json($response);
        } catch (Throwable $e) {
            report($e);
            $response = ['success' => false, 'status' => 'failed', 'retryable' => false, 'error_code' => 'INVALID_PAYLOAD', 'message' => 'O provisionamento não pôde ser aplicado.'];
            $event->update(['status' => 'failed', 'response' => $response, 'processed_at' => now()]);
            return response()->json($response, 422);
        }
    }

    public function status(Request $request): JsonResponse
    {
        $registration = $this->authenticate($request);
        $organization = filled($request->query('tenant_external_id'))
            ? Organization::query()->where('licensing_external_id', $request->query('tenant_external_id'))->first()
            : null;
        return response()->json([
            'application_registration_status' => $registration->registration_status,
            'tenant_provisioning_status' => $organization?->provisioning_status,
            'last_attempt' => $registration->last_attempt_at?->toIso8601String(),
            'last_success' => $registration->last_success_at?->toIso8601String(),
            'last_error_code' => $registration->last_error_code,
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $registration = $this->authenticate($request);
        $registration->update(['last_sync_at' => now(), 'last_attempt_at' => now(), 'last_success_at' => now(), 'last_error_code' => null]);
        return response()->json(['success' => true, 'status' => 'synchronized']);
    }

    private function registerApplication(Request $request): array
    {
        $payload = $request->validate([
            'credentials.client_id' => ['required', 'string', 'max:255'], 'credentials.client_secret' => ['required', 'string', 'min:32'],
            'credentials.webhook_secret' => ['required', 'string', 'min:32'],
        ]);
        $app = $request->input('application');
        PlatformRegistration::query()->updateOrCreate(['managed_app_uuid' => $app['uuid']], [
            'app_slug' => $app['slug'], 'client_id' => data_get($payload, 'credentials.client_id'),
            'client_secret' => data_get($payload, 'credentials.client_secret'), 'webhook_secret' => data_get($payload, 'credentials.webhook_secret'),
            'registration_status' => 'registered', 'registered_at' => now(), 'last_attempt_at' => now(), 'last_success_at' => now(), 'last_error_code' => null,
        ]);
        return ['success' => true, 'status' => 'registered', 'managed_app_uuid' => $app['uuid']];
    }

    private function provisionTenant(Request $request): array
    {
        $registration = PlatformRegistration::query()->where('managed_app_uuid', $request->input('application.uuid'))->where('registration_status', 'registered')->firstOrFail();
        $data = $request->validate([
            'customer.external_id' => ['required', 'string', 'max:100'], 'customer.name' => ['required', 'string', 'max:255'],
            'license.id' => ['required', 'string', 'max:100'], 'license.status' => ['required', 'string'],
            'plan.slug' => ['nullable', 'string', 'max:100'], 'entitlements' => ['array'], 'limits' => ['array'],
        ]);
        $customerId = data_get($data, 'customer.external_id');
        $organization = DB::transaction(function () use ($request, $data, $customerId) {
            $organization = Organization::query()->where('erpro_customer_external_id', $customerId)->lockForUpdate()->first();
            if (! $organization) {
                $organization = Organization::query()->create([
                    'name' => data_get($data, 'customer.name'), 'plan' => data_get($data, 'plan.slug') ?: Organization::PLAN_ESSENTIAL,
                    'is_active' => true, 'licensing_external_id' => (string) Str::uuid(), 'licensing_status' => $this->licenseStatus(data_get($data, 'license.status')),
                    'provisioning_status' => 'provisioned', 'erpro_customer_external_id' => $customerId,
                    'erpro_license_id' => data_get($data, 'license.id'), 'provisioning_event_id' => $request->header('X-ERPRO-Event-Id'),
                ]);
                Department::query()->create(['organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento', 'description' => 'Atendimento geral', 'is_default' => true, 'is_active' => true, 'is_public_entry' => true]);
            } else {
                $organization->update(['provisioning_status' => 'provisioned', 'erpro_license_id' => data_get($data, 'license.id'), 'licensing_status' => $this->licenseStatus(data_get($data, 'license.status'))]);
            }
            return $organization;
        });
        $registration->update(['last_sync_at' => now(), 'last_success_at' => now()]);
        return ['success' => true, 'status' => 'provisioned', 'external_id' => $organization->licensing_external_id];
    }

    private function authenticate(Request $request): PlatformRegistration
    {
        $registration = PlatformRegistration::query()->where('client_id', $request->header('X-ERPRO-CLIENT-ID'))->where('registration_status', 'registered')->first();
        abort_unless($registration && hash_equals((string) $registration->client_secret, (string) $request->header('X-ERPRO-CLIENT-SECRET')), 401);
        return $registration;
    }

    private function licenseStatus(string $status): string
    {
        return match ($status) { 'active', 'trial' => 'licensed', 'suspended' => 'suspended', 'revoked', 'cancelled', 'expired' => 'revoked', default => 'pending_activation' };
    }
}
