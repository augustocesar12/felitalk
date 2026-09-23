<?php

namespace App\Services\Billing;

use App\Jobs\RefreshErproLicense;
use App\Models\OrganizationLicense;
use App\Models\PlatformRegistration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ErproLicenseService
{
    public function refresh(OrganizationLicense $license, bool $force = false): OrganizationLicense
    {
        if (request()->attributes->has('platform_view')) {
            return $license;
        }
        if (! $force && $this->isFresh($license)) {
            return $license;
        }

        $lock = Cache::lock('erpro-license-refresh:'.$license->id, (int) config('event_engine.license_refresh_lock_seconds', 30));
        if (! $lock->get()) {
            return $license->fresh();
        }

        try {
            $license->refresh();
            if (! $force && $this->isFresh($license)) {
                return $license;
            }

            return $this->performRefresh($license);
        } finally {
            $lock->release();
        }
    }

    public function allows(OrganizationLicense $license, string $feature): bool
    {
        $license = $this->resolveSnapshot($license);

        $slugs = [$feature];
        // Existing ERPRO catalogs use a hyphen while FeliTalk uses an underscore.
        // Keep this alias even when production has an older cached config file.
        if ($feature === 'whatsapp_meta') {
            $slugs[] = 'whatsapp-meta';
        }
        $mappedSlug = config('event_engine.module_map.'.$feature);
        if (is_string($mappedSlug) && $mappedSlug !== '') {
            $slugs[] = $mappedSlug;
        }
        $slugs = array_unique($slugs);
        $entitlements = (array) ($license->snapshot['entitlements'] ?? []);
        $modules = (array) ($license->snapshot['modules'] ?? []);

        foreach ($slugs as $slug) {
            if (array_key_exists($slug, $entitlements)) {
                return $this->hasUsableGrant($license) && $entitlements[$slug] === true;
            }
        }

        $allowed = false;
        foreach ($slugs as $slug) {
            if (in_array($slug, $modules, true)) {
                $allowed = true;
                break;
            }
        }

        return $this->hasUsableGrant($license) && $allowed;
    }

    public function limit(OrganizationLicense $license, string $limit): int|float|string|null
    {
        $license = $this->resolveSnapshot($license);
        if (! $this->hasUsableGrant($license)) {
            return null;
        }

        return data_get($license->snapshot, 'limits.'.$limit);
    }

    private function resolveSnapshot(OrganizationLicense $license): OrganizationLicense
    {
        $license->refresh();
        if (! $this->isFresh($license)) {
            if ($this->hasUsableGrant($license)) {
                $this->queueRefresh($license);
            } else {
                $license = $this->refresh($license);
            }
        }

        return $license;
    }

    private function performRefresh(OrganizationLicense $license): OrganizationLicense
    {
        $attemptedAt = now();
        $base = rtrim((string) config('event_engine.erpro_url'), '/');

        try {
            if (! str_starts_with($base, 'https://') && ! (app()->environment('local', 'testing') && str_starts_with($base, 'http://'))) {
                throw new RuntimeException('Configure ERPRO_LICENSING_URL with HTTPS.');
            }

            [$headers, $payload] = $this->requestContract($license);
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->acceptJson()
                ->withHeaders($headers)
                ->post($base.'/api/licensing/validate', $payload);
            $data = $response->json();
            if (! is_array($data) || ! is_bool($data['valid'] ?? null) || $response->serverError() || $response->status() === 429) {
                throw new RuntimeException('Licensing temporarily unavailable.');
            }

            $valid = $response->successful() && $data['valid'] && $this->matchesExpectedIdentity($license, $data);
            $reason = $valid ? (string) ($data['reason'] ?? 'ok') : (string) ($data['reason'] ?? 'license_denied');
            $validUntil = $valid ? $this->validUntil($data) : now();
            $modules = $valid ? array_values((array) data_get($data, 'license.modules', [])) : [];
            $entitlements = $valid ? (array) ($data['entitlements'] ?? array_fill_keys($modules, true)) : [];
            $status = (string) ($data['status'] ?? data_get($data, 'license.status', $reason));

            $license->update([
                'deployment_type' => (string) ($data['deployment_type'] ?? $license->deployment_type ?? 'dedicated_installation'),
                'erpro_license_id' => data_get($data, 'license.id'),
                'status' => $status,
                'checked_at' => $attemptedAt,
                'last_check_attempt_at' => $attemptedAt,
                'last_validated_at' => $valid ? $attemptedAt : $license->last_validated_at,
                'last_error' => $valid ? null : $reason,
                'valid_until' => $validUntil,
                'snapshot' => [
                    'valid' => $valid,
                    'reason' => $reason,
                    'deployment_type' => $data['deployment_type'] ?? $license->deployment_type,
                    'status' => $status,
                    'customer' => $data['customer'] ?? null,
                    'tenant' => $data['tenant'] ?? null,
                    'product' => $data['product'] ?? ($data['app'] ?? null),
                    'plan' => $data['plan'] ?? data_get($data, 'license.plan'),
                    'modules' => $modules,
                    'entitlements' => $entitlements,
                    'limits' => $valid ? (array) ($data['limits'] ?? []) : [],
                    'validated_at' => $data['validated_at'] ?? $attemptedAt->toIso8601String(),
                ],
            ]);

            $license->organization()->update(['licensing_status' => $valid ? 'licensed' : $this->localDeniedStatus($reason)]);

            Log::info('erpro_license_sync_completed', [
                'organization_id' => $license->organization_id,
                'license_id' => $license->id,
                'deployment_type' => $license->deployment_type,
                'valid' => $valid,
                'reason' => $reason,
            ]);
        } catch (Throwable $exception) {
            $safeError = str($exception->getMessage())->limit(500)->toString();
            $license->update([
                'checked_at' => $attemptedAt,
                'last_check_attempt_at' => $attemptedAt,
                'last_failed_at' => $attemptedAt,
                'last_error' => $safeError,
            ]);
            Log::warning('erpro_license_sync_failed', [
                'organization_id' => $license->organization_id,
                'license_id' => $license->id,
                'deployment_type' => $license->deployment_type,
                'error' => $safeError,
            ]);
        }

        return $license->refresh();
    }

    private function requestContract(OrganizationLicense $license): array
    {
        $deployment = $license->deployment_type ?: 'dedicated_installation';
        if ($deployment === 'saas_multitenant') {
            $registration = PlatformRegistration::query()->where('app_slug', config('event_engine.erpro_app_slug', 'felitalk'))
                ->where('registration_status', 'registered')->first();
            $clientId = (string) ($registration?->client_id ?: config('event_engine.erpro_saas_client_id'));
            $clientSecret = (string) ($registration?->client_secret ?: config('event_engine.erpro_saas_client_secret'));
            $externalId = (string) $license->organization->licensing_external_id;
            if ($clientId === '' || $clientSecret === '' || $externalId === '') {
                throw new RuntimeException('ERPRO SaaS credentials or tenant identity are not configured.');
            }

            return [[
                'X-ERPRO-CLIENT-ID' => $clientId,
                'X-ERPRO-CLIENT-SECRET' => $clientSecret,
            ], [
                'app_slug' => config('event_engine.erpro_app_slug', 'felitalk'),
                'tenant_external_id' => $externalId,
                'base_url' => config('app.url'),
                'environment' => app()->environment(),
            ]];
        }

        $credentials = $license->credentials ?? [];
        foreach (['client_id', 'client_secret', 'app_slug', 'license_key', 'installation_uuid'] as $key) {
            if (blank($credentials[$key] ?? null)) {
                throw new RuntimeException('Dedicated licensing credentials are incomplete.');
            }
        }

        return [[
            'X-ERPRO-CLIENT-ID' => $credentials['client_id'],
            'X-ERPRO-CLIENT-SECRET' => $credentials['client_secret'],
        ], [
            'app_slug' => $credentials['app_slug'],
            'license_key' => $credentials['license_key'],
            'installation_uuid' => $credentials['installation_uuid'],
            'base_url' => config('app.url'),
            'domain' => parse_url(config('app.url'), PHP_URL_HOST),
            'environment' => app()->environment(),
        ]];
    }

    private function matchesExpectedIdentity(OrganizationLicense $license, array $data): bool
    {
        if (($license->deployment_type ?: 'dedicated_installation') === 'saas_multitenant') {
            return ($data['deployment_type'] ?? null) === 'saas_multitenant'
                && (string) data_get($data, 'tenant.external_id') === (string) $license->organization->licensing_external_id
                && data_get($data, 'product.slug') === config('event_engine.erpro_app_slug', 'felitalk');
        }

        $credentials = $license->credentials ?? [];

        return (string) data_get($data, 'tenant.id') === (string) $license->erpro_tenant_id
            && data_get($data, 'installation.uuid') === ($credentials['installation_uuid'] ?? null)
            && data_get($data, 'app.slug') === ($credentials['app_slug'] ?? null)
            && data_get($data, 'license.key') === ($credentials['license_key'] ?? null);
    }

    private function validUntil(array $data): Carbon
    {
        $until = now()->addHours((int) config('event_engine.license_grace_hours', 24));
        $expiry = data_get($data, 'license.grace_until') ?? ($data['expires_at'] ?? data_get($data, 'license.expires_at'));
        if ($expiry) {
            $until = $until->min(Carbon::parse($expiry)->endOfDay());
        }

        return $until;
    }

    private function isFresh(OrganizationLicense $license): bool
    {
        $attempt = $license->last_check_attempt_at ?? $license->checked_at;

        return $attempt?->gt(now()->subMinutes((int) config('event_engine.license_cache_minutes', 15))) ?? false;
    }

    private function hasUsableGrant(OrganizationLicense $license): bool
    {
        return ($license->snapshot['valid'] ?? false) && $license->valid_until?->isFuture();
    }

    private function queueRefresh(OrganizationLicense $license): void
    {
        $key = 'erpro-license-refresh-queued:'.$license->id;
        if (Cache::add($key, true, (int) config('event_engine.license_refresh_queue_ttl_seconds', 60))) {
            RefreshErproLicense::dispatch($license->id, $key);
        }
    }

    private function localDeniedStatus(string $reason): string
    {
        return match (true) {
            str_contains($reason, 'revoked'), str_contains($reason, 'cancelled') => 'revoked',
            str_contains($reason, 'suspended'), str_contains($reason, 'blocked'), str_contains($reason, 'inactive'), str_contains($reason, 'expired') => 'suspended',
            default => 'pending_activation',
        };
    }
}
