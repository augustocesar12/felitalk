<?php

namespace App\Services\Features;

use App\Models\Organization;
use InvalidArgumentException;

final readonly class FeatureManager
{
    public function __construct(private EntitlementService $entitlements) {}

    public function enabled(Organization $organization, string $capability): bool
    {
        if (! array_key_exists($capability, config('features.catalog', []))) {
            throw new InvalidArgumentException("Unknown core capability [{$capability}].");
        }

        return $this->entitlements->allows($organization, $capability);
    }

    /** @return array<string, string> */
    public function enabledLabels(Organization $organization): array
    {
        return collect(config('features.catalog', []))
            ->filter(fn (array $definition, string $capability): bool => $this->enabled($organization, $capability))
            ->mapWithKeys(fn (array $definition, string $capability): array => [$capability => $definition['label']])
            ->all();
    }
}
