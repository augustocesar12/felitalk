<?php

namespace App\Services\Messaging;

use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Models\WhatsappInstance;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Platform-only operational configuration; commercial entitlements remain with ERPRO. */
final class GovernorConfigurationWriter
{
    public function change(
        User $actor,
        string $scope,
        GovernorMode $mode,
        string $reason,
        ?int $organizationId = null,
        ?int $whatsappInstanceId = null,
        ?GovernorPolicyId $policy = null,
    ): void {
        if (! $actor->exists || ! $actor->is_platform_admin || ! $actor->is_active) {
            throw new InvalidArgumentException('An active platform administrator is required.');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('An audit reason is required.');
        }
        if (! in_array($scope, ['global', 'tenant', 'instance', 'policy'], true)) {
            throw new InvalidArgumentException('Unknown Governor scope.');
        }
        if ($scope === 'global' && ($organizationId !== null || $whatsappInstanceId !== null || $policy !== null)) {
            throw new InvalidArgumentException('Global mode cannot target a tenant, instance or policy.');
        }
        if ($scope !== 'global' && ! ($scope === 'policy' && $policy !== null && $organizationId === null)
            && (! $organizationId || $organizationId <= 0)) {
            throw new InvalidArgumentException('A tenant ID is required.');
        }
        if ($scope === 'policy' && $organizationId === null && $whatsappInstanceId !== null) {
            throw new InvalidArgumentException('An instance policy requires a tenant ID.');
        }
        if ($scope === 'tenant' && ($whatsappInstanceId !== null || $policy !== null)) {
            throw new InvalidArgumentException('Tenant mode cannot target an instance or policy.');
        }
        if ($scope === 'instance' && (! $whatsappInstanceId || $policy !== null)) {
            throw new InvalidArgumentException('Instance mode requires one instance and no policy.');
        }
        if ($scope === 'policy' && $policy === null) {
            throw new InvalidArgumentException('A known Governor policy is required.');
        }

        DB::transaction(function () use ($actor, $scope, $mode, $reason, $organizationId, $whatsappInstanceId, $policy): void {
            if ($scope === 'global' || ($scope === 'policy' && $organizationId === null)) {
                $setting = PlatformSetting::query()->firstOrCreate(
                    ['key' => GovernorScopeResolver::GLOBAL_SETTING_KEY],
                    ['value' => ['mode' => GovernorMode::Off->value]],
                );
                $setting = PlatformSetting::query()->whereKey($setting->id)->lockForUpdate()->firstOrFail();
                $configuration = $setting->value ?? [];
                $previous = $this->setConfiguration($configuration, $scope, $mode, $policy);
                $setting->value = $configuration;
                $setting->save();
            } elseif ($whatsappInstanceId !== null) {
                $instance = WhatsappInstance::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($whatsappInstanceId)
                    ->lockForUpdate()->firstOrFail();
                $settings = $instance->settings ?? [];
                $configuration = $settings[GovernorScopeResolver::SETTINGS_KEY] ?? [];
                $previous = $this->setConfiguration($configuration, $scope, $mode, $policy);
                $settings[GovernorScopeResolver::SETTINGS_KEY] = $configuration;
                $instance->settings = $settings;
                $instance->save();
            } else {
                $organization = Organization::query()->whereKey($organizationId)->lockForUpdate()->firstOrFail();
                $settings = $organization->settings ?? [];
                $configuration = $settings[GovernorScopeResolver::SETTINGS_KEY] ?? [];
                $previous = $this->setConfiguration($configuration, $scope, $mode, $policy);
                $settings[GovernorScopeResolver::SETTINGS_KEY] = $configuration;
                $organization->settings = $settings;
                $organization->save();
            }

            PlatformAuditLog::query()->create([
                'actor_id' => $actor->id,
                'organization_id' => $organizationId,
                'action' => 'message_governor.mode_changed',
                'route' => 'artisan:governor:mode',
                'metadata' => [
                    'scope' => $scope,
                    'whatsapp_instance_id' => $whatsappInstanceId,
                    'policy' => $policy?->value,
                    'previous_mode' => $previous,
                    'mode' => $mode->value,
                    'reason' => trim($reason),
                ],
            ]);
        });
    }

    private function setConfiguration(array &$configuration, string $scope, GovernorMode $mode, ?GovernorPolicyId $policy): ?string
    {
        if ($scope === 'policy') {
            if (! isset($configuration['mode']) || GovernorMode::tryFrom((string) $configuration['mode']) === null) {
                throw new InvalidArgumentException('Set the containing tenant or instance mode before a policy.');
            }
            $policies = $configuration['policies'] ?? [];
            if (! is_array($policies)) {
                throw new InvalidArgumentException('The existing policy configuration is invalid.');
            }
            $previous = $policies[$policy->value] ?? null;
            $policies[$policy->value] = $mode->value;
            $configuration['policies'] = $policies;

            return is_string($previous) ? $previous : null;
        }

        $previous = $configuration['mode'] ?? null;
        $configuration['mode'] = $mode->value;

        return is_string($previous) ? $previous : null;
    }
}
