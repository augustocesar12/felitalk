<?php

namespace App\Http\Controllers;

use App\Jobs\RefreshErproLicense;
use App\Models\ErproLicenseEvent;
use App\Models\Organization;
use App\Models\PlatformRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ErproLicenseWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $registration = PlatformRegistration::query()->where('app_slug', config('event_engine.erpro_app_slug', 'felitalk'))
            ->where('registration_status', 'registered')->first();
        $secret = (string) ($registration?->webhook_secret ?: config('event_engine.erpro_webhook_secret'));
        $timestamp = (string) $request->header('X-ERPRO-Timestamp', '');
        $signature = (string) $request->header('X-ERPRO-Signature', '');
        $eventId = (string) $request->header('X-ERPRO-Event-Id', '');
        $rawBody = $request->getContent();

        abort_unless($secret !== '' && ctype_digit($timestamp), 401, 'Webhook de licenciamento nao configurado ou invalido.');
        abort_if(abs(now()->timestamp - (int) $timestamp) > (int) config('event_engine.erpro_webhook_replay_seconds', 300), 401, 'Webhook expirado.');
        abort_unless($signature !== '' && hash_equals(hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret), $signature), 401, 'Assinatura invalida.');

        $payload = $request->validate([
            'event_id' => ['required', 'uuid'],
            'type' => ['required', 'in:license.activated,license.updated,license.suspended,license.revoked,entitlements.updated'],
            'occurred_at' => ['required', 'date'],
            'product.slug' => ['required', 'string'],
            'tenant.external_id' => ['required', 'string', 'max:100'],
            'license.id' => ['required', 'integer'],
            'license.status' => ['required', 'string'],
        ]);
        abort_unless($eventId === $payload['event_id'], 422, 'Event ID divergente.');
        abort_unless(data_get($payload, 'product.slug') === config('event_engine.erpro_app_slug', 'felitalk'), 422, 'Evento destinado a outro produto.');

        $externalId = (string) data_get($payload, 'tenant.external_id');
        $organization = Organization::query()->where('licensing_external_id', $externalId)->first();
        abort_unless($organization, 404, 'Tenant SaaS nao encontrado.');

        $event = ErproLicenseEvent::query()->firstOrCreate(['event_id' => $eventId], [
            'event_type' => $payload['type'],
            'tenant_external_id' => $externalId,
            'organization_id' => $organization->id,
            'status' => 'accepted',
            'payload' => $payload,
            'received_at' => now(),
        ]);

        if (! $event->wasRecentlyCreated) {
            return response()->json(['accepted' => true, 'duplicate' => true]);
        }

        $license = $organization->license;
        if ($license) {
            RefreshErproLicense::dispatch($license->id, null, $event->id);
        } else {
            $event->update(['status' => 'license_binding_missing']);
        }

        return response()->json(['accepted' => true], 202);
    }
}
