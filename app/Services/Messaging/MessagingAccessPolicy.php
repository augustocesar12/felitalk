<?php

namespace App\Services\Messaging;

use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use App\Tenancy\TenantContext;

final readonly class MessagingAccessPolicy
{
    public function __construct(private OnboardingManager $onboarding, private TenantContext $tenants) {}

    public function allows(WhatsappInstance $instance, bool $requireTenant = false): bool
    {
        $organization = $instance->organization;

        if (($requireTenant && ! $this->tenants->hasTenant())
            || ($this->tenants->hasTenant() && $this->tenants->id() !== (int) $instance->organization_id)) {
            return false;
        }

        if (! $instance->is_active || ! $organization || ! $organization->is_active
            || ! $organization->isCommerciallyAuthorized() || ! $this->onboarding->isProvisioned($organization)
            || ! $organization->hasFeature('attendance')) {
            return false;
        }

        $feature = match ($instance->provider) {
            'whatsapp_cloud_api' => 'whatsapp_meta',
            'evolution_go' => 'evolution',
            default => null,
        };

        return $feature !== null && $this->onboarding->providerAllowed($organization, $feature);
    }
}
