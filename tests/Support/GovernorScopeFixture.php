<?php

namespace Tests\Support;

use App\Models\Organization;
use App\Models\PlatformSetting;
use App\Models\WhatsappInstance;
use App\Services\Messaging\GovernorPolicyId;
use App\Services\Messaging\GovernorScopeResolver;

final class GovernorScopeFixture
{
    public static function enableAll(Organization $organization, WhatsappInstance $instance): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => GovernorScopeResolver::GLOBAL_SETTING_KEY],
            ['value' => ['mode' => 'enforce']],
        );
        $policies = array_fill_keys(array_map(
            static fn (GovernorPolicyId $policy): string => $policy->value,
            GovernorPolicyId::cases(),
        ), 'enforce');
        $organization->settings = array_merge($organization->settings ?? [], [
            GovernorScopeResolver::SETTINGS_KEY => ['mode' => 'enforce', 'policies' => $policies],
        ]);
        $organization->save();
        $instance->settings = array_merge($instance->settings ?? [], [
            GovernorScopeResolver::SETTINGS_KEY => ['mode' => 'enforce', 'policies' => $policies],
        ]);
        $instance->save();
    }
}
