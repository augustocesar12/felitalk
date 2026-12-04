<?php

namespace App\Services\Messaging;

use App\Models\Organization;
use App\Models\PlatformSetting;
use App\Models\WhatsappInstance;
use Throwable;

/** Reads committed configuration for every decision; no worker-local or shared cache. */
final class GovernorScopeResolver
{
    public const GLOBAL_SETTING_KEY = 'message_governor.global';

    public const SETTINGS_KEY = 'message_governor';

    public function resolve(OutboundMessageIntent $intent): GovernorScopeResolution
    {
        return $this->resolveScope($intent->organizationId, $intent->whatsappInstanceId);
    }

    public function resolveScope(int $organizationId, int $whatsappInstanceId): GovernorScopeResolution
    {
        if ($organizationId <= 0 || $whatsappInstanceId <= 0) {
            return GovernorScopeResolution::off($organizationId, $whatsappInstanceId, 'invalid_identity');
        }

        $legacyCeiling = $this->legacyCeiling();
        if ($legacyCeiling === GovernorMode::Off) {
            return GovernorScopeResolution::off($organizationId, $whatsappInstanceId, 'legacy_global_off');
        }

        try {
            $global = PlatformSetting::query()->where('key', self::GLOBAL_SETTING_KEY)->first();
            $organization = Organization::query()->whereKey($organizationId)->first();
            $instance = WhatsappInstance::query()
                ->whereKey($whatsappInstanceId)
                ->where('organization_id', $organizationId)
                ->first();
        } catch (Throwable) {
            return GovernorScopeResolution::off($organizationId, $whatsappInstanceId, 'configuration_unavailable');
        }

        if (! $organization || ! $instance) {
            return GovernorScopeResolution::off($organizationId, $whatsappInstanceId, 'scope_not_found');
        }

        $globalConfig = $global?->value;
        $tenantConfig = $this->scopedConfiguration($organization->settings);
        $instanceConfig = $this->scopedConfiguration($instance->settings);
        $resolutionStatus = 'resolved';
        foreach ([$globalConfig, $tenantConfig, $instanceConfig] as $configuration) {
            if ($configuration !== null && ! $this->validConfiguration($configuration)) {
                $resolutionStatus = 'invalid_configuration';
                break;
            }
        }
        if ($resolutionStatus === 'resolved' && ($globalConfig === null || $tenantConfig === null)) {
            $resolutionStatus = 'absent_configuration';
        }
        $globalMode = $this->mode($globalConfig);
        $tenantMode = $this->mode($tenantConfig);
        $instanceMode = $this->mode($instanceConfig, $tenantMode);
        $mode = GovernorMode::minimum($legacyCeiling, $globalMode, $tenantMode, $instanceMode);

        $policies = [];
        $globalPolicies = [];
        $tenantPolicies = [];
        $instancePolicies = [];
        foreach (GovernorPolicyId::cases() as $policy) {
            $globalPolicy = $this->policyMode($globalConfig, $policy, $policy === GovernorPolicyId::AntiLoop ? GovernorMode::Off : $globalMode);
            $tenantPolicy = $this->policyMode($tenantConfig, $policy);
            $instancePolicy = $this->policyMode($instanceConfig, $policy, $tenantPolicy);
            $globalPolicies[$policy->value] = $globalPolicy->value;
            $tenantPolicies[$policy->value] = $tenantPolicy->value;
            $instancePolicies[$policy->value] = $instancePolicy->value;
            $legacyPolicy = match ($policy) {
                GovernorPolicyId::HumanPrecedence => config('message_governor.human_precedence.enabled', false)
                    ? GovernorMode::Enforce : GovernorMode::Off,
                GovernorPolicyId::Cooldown => config('message_governor.cooldown.enabled', false)
                    ? GovernorMode::Enforce : GovernorMode::Off,
                GovernorPolicyId::DuplicateSuppression => GovernorMode::Enforce,
                GovernorPolicyId::AntiLoop => GovernorMode::tryFrom((string) config('message_governor.anti_loop.mode', 'off')) ?? GovernorMode::Off,
            };
            $policies[$policy->value] = GovernorMode::minimum($mode, $globalPolicy, $tenantPolicy, $instancePolicy, $legacyPolicy);
        }

        return new GovernorScopeResolution(
            $organizationId,
            $whatsappInstanceId,
            $mode,
            $policies,
            [
                'legacy_ceiling' => $legacyCeiling->value,
                'global' => $globalMode->value,
                'global_policies' => $globalPolicies,
                'tenant' => $tenantMode->value,
                'instance' => $instanceMode->value,
                'tenant_policies' => $tenantPolicies,
                'instance_policies' => $instancePolicies,
            ],
            [
                'global_updated_at' => $global?->updated_at?->toISOString(),
                'tenant_updated_at' => $organization->updated_at?->toISOString(),
                'instance_updated_at' => $instance->updated_at?->toISOString(),
            ],
            $mode === GovernorMode::Off && (
                $this->isExplicitlyOff($globalConfig)
                || $this->isExplicitlyOff($tenantConfig)
                || $this->isExplicitlyOff($instanceConfig)
            ) ? 'explicit_off' : $resolutionStatus,
        );
    }

    private function isExplicitlyOff(mixed $configuration): bool
    {
        return is_array($configuration) && ($configuration['mode'] ?? null) === GovernorMode::Off->value;
    }

    private function validConfiguration(mixed $configuration): bool
    {
        if (! is_array($configuration) || ! is_string($configuration['mode'] ?? null)
            || GovernorMode::tryFrom($configuration['mode']) === null) {
            return false;
        }
        $policies = $configuration['policies'] ?? [];
        if (! is_array($policies)) {
            return false;
        }
        foreach ($policies as $policyMode) {
            if (! is_string($policyMode) || GovernorMode::tryFrom($policyMode) === null) {
                return false;
            }
        }

        return true;
    }

    private function legacyCeiling(): GovernorMode
    {
        if (config('message_governor.enabled', false)) {
            return GovernorMode::Enforce;
        }

        return config('message_governor.shadow_enabled', false)
            ? GovernorMode::Shadow : GovernorMode::Off;
    }

    private function mode(mixed $configuration, GovernorMode $missing = GovernorMode::Off): GovernorMode
    {
        if ($configuration === null) {
            return $missing;
        }

        if (! is_array($configuration) || ! array_key_exists('mode', $configuration)) {
            return GovernorMode::Off;
        }

        return is_string($configuration['mode'])
            ? (GovernorMode::tryFrom($configuration['mode']) ?? GovernorMode::Off)
            : GovernorMode::Off;
    }

    private function policyMode(mixed $configuration, GovernorPolicyId $policy, GovernorMode $missing = GovernorMode::Off): GovernorMode
    {
        if ($configuration === null) {
            return $missing;
        }

        if (! is_array($configuration)) {
            return GovernorMode::Off;
        }

        $policies = $configuration['policies'] ?? [];
        if (! is_array($policies)) {
            return GovernorMode::Off;
        }

        return $this->mode(array_key_exists($policy->value, $policies)
            ? ['mode' => $policies[$policy->value]] : null, $missing);
    }

    private function scopedConfiguration(mixed $settings): mixed
    {
        // Invalid JSON roots are not equivalent to an absent instance override.
        return $settings === null ? null
            : (is_array($settings) ? ($settings[self::SETTINGS_KEY] ?? null) : ['mode' => 'invalid']);
    }
}
