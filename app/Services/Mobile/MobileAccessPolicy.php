<?php

namespace App\Services\Mobile;

use App\Models\Organization;
use App\Models\User;
use App\Services\Billing\CommercialEntitlementService;
use App\Services\Features\EntitlementService;
use App\Services\Onboarding\OnboardingManager;

final readonly class MobileAccessPolicy
{
    public function __construct(
        private EntitlementService $entitlements,
        private OnboardingManager $onboarding,
    ) {}

    public function allowsOrganization(Organization $organization): bool
    {
        return $organization->is_active
            && $organization->isCommerciallyAuthorized()
            && $this->onboarding->isProvisioned($organization)
            && $this->entitlements->allows($organization, 'attendance')
            && $this->mobileGranted($organization);
    }

    private function mobileGranted(Organization $organization): bool
    {
        $organization->loadMissing('license');
        $local = (array) data_get($organization->settings, 'feature_entitlements', []);
        if (($local['mobile.access'] ?? null) === false) {
            return false;
        }
        if ($organization->license === null) {
            return $organization->usesLegacyLocalLicensing();
        }
        // Absence preserves the previous contract. Explicit false is authoritative.
        $grant = app(CommercialEntitlementService::class)->entitlement($organization->license, 'mobile.access');

        return $grant === null || ($grant && $this->entitlements->allows($organization, 'mobile.access'));
    }

    public function allows(User $user): bool
    {
        $user->loadMissing('organization.license');

        return $user->is_active
            && ! $user->isSuperAdmin()
            && $user->organization !== null
            && $this->allowsOrganization($user->organization);
    }

    /** @return array<string, bool> */
    public function capabilities(User $user): array
    {
        $organization = $user->organization;
        if (! $organization || ! $this->allows($user)) {
            return [];
        }

        return collect([
            'attendance',
            'scheduling.enabled',
            'automation',
            'ai',
            'audio_transcription',
            'payments',
            'digital_sales',
            'whatsapp_meta',
            'evolution',
        ])->mapWithKeys(fn (string $capability): array => [
            $capability => $this->entitlements->allows($organization, $capability),
        ])->all() + ['mobile.access' => true];
    }
}
