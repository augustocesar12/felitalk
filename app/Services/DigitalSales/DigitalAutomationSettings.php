<?php

namespace App\Services\DigitalSales;

use App\Models\Organization;
use Illuminate\Support\Facades\DB;

final class DigitalAutomationSettings
{
    public function enabled(Organization $organization): bool
    {
        return data_get($organization->settings, 'digital_sales.automation_enabled') === true;
    }

    public function update(int $organizationId, int $userId, bool $enabled): void
    {
        DB::transaction(function () use ($organizationId, $userId, $enabled) {
            $organization = Organization::whereKey($organizationId)->lockForUpdate()->firstOrFail();
            $settings = $organization->settings ?? [];
            data_set($settings, 'digital_sales.automation_enabled', $enabled);
            data_set($settings, 'digital_sales.automation_updated_by', $userId);
            data_set($settings, 'digital_sales.automation_updated_at', now()->toIso8601String());
            $organization->update(['settings' => $settings]);
        });
    }
}
