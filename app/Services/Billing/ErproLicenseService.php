<?php

namespace App\Services\Billing;

use App\Models\OrganizationLicense;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

class ErproLicenseService
{
    public function refresh(OrganizationLicense $license, bool $force = false): OrganizationLicense
    {
        // A support preview uses only the stored grant; never changes the customer's license.
        if (request()->attributes->has('platform_view')) {
            return $license;
        }
        if (! $force && $license->checked_at?->gt(now()->subMinutes(config('event_engine.license_cache_minutes')))) {
            return $license;
        }
        $base = rtrim((string) config('event_engine.erpro_url'), '/');
        if (! str_starts_with($base, 'https://') && ! (app()->environment('local', 'testing') && str_starts_with($base, 'http://'))) {
            throw new \RuntimeException('Configure ERPRO_LICENSING_URL with HTTPS.');
        }
        $c = $license->credentials;
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->acceptJson()->withHeaders([
                'X-ERPRO-CLIENT-ID' => $c['client_id'], 'X-ERPRO-CLIENT-SECRET' => $c['client_secret'],
            ])->post($base.'/api/licensing/validate', [
                'app_slug' => $c['app_slug'], 'license_key' => $c['license_key'],
                'installation_uuid' => $c['installation_uuid'], 'base_url' => config('app.url'),
                'domain' => parse_url(config('app.url'), PHP_URL_HOST), 'environment' => app()->environment(),
            ]);
            $data = $response->json();
            if (! is_array($data) || ! is_bool($data['valid'] ?? null) || $response->serverError() || $response->status() === 429) {
                throw new \RuntimeException('Licensing temporarily unavailable.');
            }
            $valid = $response->successful() && $data['valid']
                && (string) ($data['tenant']['id'] ?? '') === $license->erpro_tenant_id
                && ($data['installation']['uuid'] ?? null) === $c['installation_uuid']
                && ($data['app']['slug'] ?? null) === $c['app_slug']
                && ($data['license']['key'] ?? null) === $c['license_key'];
            $until = now()->addHours(config('event_engine.license_grace_hours'));
            $expiry = $data['license']['grace_until'] ?? $data['license']['expires_at'] ?? null;
            if ($expiry) {
                $until = $until->min(Carbon::parse($expiry)->endOfDay());
            }
            $license->update(['checked_at' => now(), 'valid_until' => $valid ? $until : now(), 'snapshot' => [
                'valid' => $valid, 'reason' => $valid ? ($data['reason'] ?? 'ok') : 'license_denied',
                'modules' => $valid ? (array) ($data['license']['modules'] ?? []) : [],
                'plan' => $data['license']['plan'] ?? null,
            ]]);
        } catch (ConnectionException|\RuntimeException $e) {
            // Previously validated grants survive a short outage, never beyond valid_until.
            $license->update(['checked_at' => now()]);
        }

        return $license->refresh();
    }

    public function allows(OrganizationLicense $license, string $feature): bool
    {
        $license = $this->refresh($license);
        $slug = config('event_engine.module_map.'.$feature, $feature);

        return ($license->snapshot['valid'] ?? false) && $license->valid_until?->isFuture()
            && in_array($slug, $license->snapshot['modules'] ?? [], true);
    }
}
