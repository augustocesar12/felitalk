<?php

namespace App\Services\Provisioning;

use App\Jobs\RefreshErproLicense;
use App\Jobs\SendTenantActivationEmails;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationDomain;
use App\Models\OrganizationLicense;
use App\Models\OrganizationOnboarding;
use App\Models\PlatformRegistration;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

final class TenantActivationService
{
    /** @param  array<string, mixed>  $payload */
    public function provision(array $payload, string $eventId): Organization
    {
        $customerId = trim((string) data_get($payload, 'customer.external_id'));
        if ($customerId === '') {
            throw new RuntimeException('CUSTOMER_ID_REQUIRED');
        }

        [$organization, $license, $administrator, $sendInvitation] = DB::transaction(function () use ($payload, $eventId, $customerId) {
            $organization = Organization::query()->where('erpro_customer_external_id', $customerId)->lockForUpdate()->first();
            $isNew = ! $organization;
            if (! $organization) {
                $organization = new Organization([
                    'name' => $this->nonBlank(data_get($payload, 'customer.name')) ?: 'Organização '.$customerId,
                    'is_active' => true,
                    'licensing_external_id' => (string) Str::uuid(),
                    'erpro_customer_external_id' => $customerId,
                ]);
            }

            $organization->fill($this->organizationAttributes($organization, $payload, $isNew));
            $organization->forceFill([
                'plan' => $this->nonBlank(data_get($payload, 'plan.slug')) ?: $organization->plan ?: Organization::PLAN_ESSENTIAL,
                'licensing_status' => $this->licenseStatus((string) data_get($payload, 'license.status')),
                'provisioning_status' => 'provisioned',
                'erpro_license_id' => (string) data_get($payload, 'license.id'),
                'provisioning_event_id' => $organization->provisioning_event_id ?: $eventId,
            ])->save();

            if ($isNew) {
                Department::query()->create([
                    'organization_id' => $organization->id, 'name' => 'Atendimento', 'slug' => 'atendimento',
                    'description' => 'Atendimento geral', 'is_default' => true, 'is_active' => true,
                    'is_public_entry' => true, 'sort_order' => 0,
                ]);
            }

            $license = $this->ensureLicense($organization, $payload);
            $administrator = $this->ensureAdministrator($organization, $payload);
            $this->ensureDomain($organization, $payload);
            $state = OrganizationOnboarding::query()->firstOrCreate(
                ['organization_id' => $organization->id],
                ['status' => 'not_started', 'current_step' => 'organization', 'last_activity_at' => now()]
            );
            $metadata = $state->metadata ?? [];
            $inviteEmail = $administrator?->email;
            $sendInvitation = $administrator && ($metadata['activation_invitation_email'] ?? null) !== $inviteEmail;
            if ($sendInvitation) {
                $metadata['activation_invitation_email'] = $inviteEmail;
                $metadata['activation_invitation_status'] = 'queued';
                $metadata['activation_invitation_queued_at'] = now()->toIso8601String();
                $state->forceFill(['metadata' => $metadata, 'last_activity_at' => now()])->save();
            }

            return [$organization, $license, $administrator, $sendInvitation];
        });

        if ($sendInvitation && $administrator) {
            SendTenantActivationEmails::dispatch(
                $organization->id,
                $administrator->id,
                $this->nonBlank(data_get($payload, 'customer.email'))
            );
        }
        RefreshErproLicense::dispatch($license->id, 'tenant-provision-'.$license->id)->delay(now()->addSeconds(5));

        return $organization->fresh();
    }

    /** @return array<string, mixed> */
    private function organizationAttributes(Organization $organization, array $payload, bool $isNew): array
    {
        $map = [
            'name' => 'customer.name', 'legal_name' => 'customer.legal_name', 'document' => 'customer.document',
            'email' => 'customer.email', 'phone' => 'customer.phone', 'timezone' => 'customer.timezone',
        ];
        $attributes = [];
        foreach ($map as $field => $path) {
            $incoming = $this->nonBlank(data_get($payload, $path));
            if ($incoming !== null && ($isNew || blank($organization->{$field}))) {
                $attributes[$field] = $incoming;
            }
        }

        return $attributes;
    }

    private function ensureLicense(Organization $organization, array $payload): OrganizationLicense
    {
        $active = in_array((string) data_get($payload, 'license.status'), ['active', 'trial'], true);
        $expires = data_get($payload, 'license.grace_until') ?: data_get($payload, 'license.expires_at');
        $validUntil = $active ? ($expires ? Carbon::parse($expires)->endOfDay() : now()->addDay()) : now();
        $entitlements = (array) data_get($payload, 'entitlements', []);
        $modules = array_keys(array_filter($entitlements, fn ($enabled) => $enabled === true));

        return OrganizationLicense::query()->updateOrCreate(['organization_id' => $organization->id], [
            'deployment_type' => 'saas_multitenant',
            'erpro_tenant_id' => (string) data_get($payload, 'customer.external_id'),
            'erpro_license_id' => data_get($payload, 'license.id'),
            'credentials' => [],
            'status' => (string) data_get($payload, 'license.status', 'pending'),
            'snapshot' => [
                'schema_version' => is_array(data_get($payload, 'commercial_contract.entitlements')) ? 2 : 1,
                'commercial_contract' => $active && is_array($payload['commercial_contract'] ?? null) ? $payload['commercial_contract'] : [],
                'valid' => $active, 'reason' => $active ? 'provisioned' : 'license_denied',
                'deployment_type' => 'saas_multitenant', 'status' => data_get($payload, 'license.status'),
                'customer' => data_get($payload, 'customer'), 'tenant' => ['external_id' => $organization->licensing_external_id],
                'product' => ['slug' => 'felitalk'], 'plan' => data_get($payload, 'plan'), 'modules' => $modules,
                'entitlements' => $entitlements, 'limits' => (array) data_get($payload, 'limits', []),
                'validated_at' => now()->toIso8601String(),
            ],
            'checked_at' => now(), 'last_check_attempt_at' => now(),
            'last_validated_at' => $active ? now() : null, 'last_error' => $active ? null : 'license_denied',
            'valid_until' => $validUntil,
        ]);
    }

    private function ensureAdministrator(Organization $organization, array $payload): ?User
    {
        $email = strtolower(trim((string) data_get($payload, 'administrator.email')));
        $name = trim((string) data_get($payload, 'administrator.name'));
        if ($email === '' && $name === '') {
            return null;
        }
        if ($email === '' || $name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('ADMINISTRATOR_INVALID');
        }

        $existing = User::query()->where('email', $email)->first();
        if ($existing && $existing->organization_id !== $organization->id) {
            throw new RuntimeException('ADMIN_EMAIL_CONFLICT');
        }

        if (! $existing) {
            $existing = User::query()->create([
                'organization_id' => $organization->id, 'name' => $name, 'email' => $email,
                'password' => Hash::make(Str::random(64)), 'role' => User::ROLE_ADMIN,
                'is_active' => true, 'tutorials_enabled' => true,
            ]);
        } else {
            $existing->forceFill(['name' => $name, 'role' => User::ROLE_ADMIN, 'is_active' => true, 'is_platform_admin' => false])->save();
        }

        return $existing;
    }

    private function ensureDomain(Organization $organization, array $payload): void
    {
        $type = (string) data_get($payload, 'access_domain.type', 'canonical');
        $host = strtolower(trim((string) data_get($payload, 'access_domain.hostname')));
        if ($type === 'canonical' || $host === '') {
            return;
        }
        if (! in_array($type, ['managed_subdomain', 'custom'], true)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('DOMAIN_INVALID');
        }

        $conflict = OrganizationDomain::query()->where('domain', $host)->where('organization_id', '!=', $organization->id)->exists();
        if ($conflict) {
            throw new RuntimeException('DOMAIN_ALREADY_ASSIGNED');
        }
        OrganizationDomain::query()->where('organization_id', $organization->id)->update(['is_primary' => false]);
        OrganizationDomain::query()->updateOrCreate(['organization_id' => $organization->id, 'domain' => $host], [
            'type' => $type, 'verification_token' => Str::random(48), 'status' => 'pending_verification',
            'ssl_status' => 'pending', 'is_primary' => true,
        ]);
    }

    private function nonBlank(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function licenseStatus(string $status): string
    {
        return match ($status) {
            'active', 'trial' => 'licensed',
            'suspended' => 'suspended',
            'revoked', 'cancelled', 'expired' => 'revoked',
            default => 'pending_activation',
        };
    }
}
