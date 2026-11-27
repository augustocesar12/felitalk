<?php

namespace App\Services\Scheduling;

use App\Models\Conversation;
use App\Models\IntegrationApplication;
use App\Services\Features\EntitlementService;
use Illuminate\Support\Str;

final class ServicesAutomationPolicy
{
    public function configuration(Conversation $conversation): array
    {
        return (array) data_get($conversation->organization->settings, 'services_automation', []);
    }

    public function enabled(Conversation $conversation, ?IntegrationApplication $application = null): bool
    {
        $organization = $conversation->organization;
        $config = $this->configuration($conversation);
        $instance = $conversation->whatsappInstance;
        if (data_get($organization->settings, 'automation_engine') !== 'external') {
            return false;
        }
        if (! Str::isUuid((string) $organization->licensing_external_id)) {
            return false;
        }
        if (($config['engine'] ?? null) !== 'n8n_v2' || ($config['enabled'] ?? false) !== true || ! $organization->is_active || ! $organization->isCommerciallyAuthorized() || ! $instance || ! $instance->is_active || (int) $instance->organization_id !== (int) $organization->id || ! in_array($instance->status, ['connected', 'online'], true)) {
            return false;
        }
        if (! is_array($config['instance_ids'] ?? null) || ! in_array((int) $instance->id, array_map('intval', $config['instance_ids']), true) || empty($config['workflow_id']) || empty($config['workflow_version']) || empty($config['integration_application_id'])) {
            return false;
        }
        $bound = $application ?? IntegrationApplication::where('organization_id', $organization->id)->whereKey($config['integration_application_id'])->first();
        if (! $bound || ! $bound->is_active || ($bound->expires_at && $bound->expires_at->isPast()) || ! in_array('messages:send', $bound->permissions ?? [], true)) {
            return false;
        }
        if ($application && ((int) $application->id !== (int) $config['integration_application_id'] || (int) $application->organization_id !== (int) $organization->id)) {
            return false;
        }
        foreach (['attendance', 'scheduling.enabled', 'automation'] as $feature) {
            if (! app(EntitlementService::class)->allows($organization, $feature)) {
                return false;
            }
        }

        return true;
    }

    public function accepts(Conversation $conversation, IntegrationApplication $app): bool
    {
        if ($this->configuration($conversation) !== []) {
            return $this->enabled($conversation, $app);
        }

        return (int) $conversation->organization_id === (int) config('guided_scheduling.pilot_organization_id');
    }
}
