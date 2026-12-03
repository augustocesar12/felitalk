<?php

namespace App\Services\Scheduling;

use App\Models\Conversation;
use App\Models\IntegrationApplication;
use App\Services\Features\EntitlementService;
use Illuminate\Support\Str;

final class ServicesAutomationPolicy
{
    public const ENGINE_TRADITIONAL = 'guided_scheduling';

    public const ENGINE_V2 = 'services_v2';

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

    public function accepts(Conversation $conversation, ?IntegrationApplication $app = null): bool
    {
        if ($this->engine($conversation) === self::ENGINE_V2) {
            return $this->enabled($conversation, $app);
        }

        return $this->traditionalEnabled($conversation, $app);
    }

    public function engine(Conversation $conversation): string
    {
        $config = $this->configuration($conversation);

        return ($config['engine'] ?? null) === 'n8n_v2'
            ? self::ENGINE_V2
            : self::ENGINE_TRADITIONAL;
    }

    public function traditionalEnabled(Conversation $conversation, ?IntegrationApplication $application = null): bool
    {
        $organization = $conversation->organization;
        $instance = $conversation->whatsappInstance;
        if (data_get($organization->settings, 'automation_engine') !== 'external'
            || ! $organization->is_active
            || ! $organization->isCommerciallyAuthorized()
            || ! $instance
            || ! $instance->is_active
            || (int) $instance->organization_id !== (int) $organization->id
            || ! in_array($instance->status, ['connected', 'online'], true)) {
            return false;
        }
        if ($application && ((int) $application->organization_id !== (int) $organization->id
            || ! $application->is_active
            || ($application->expires_at && $application->expires_at->isPast())
            || ! in_array('messages:send', $application->permissions ?? [], true))) {
            return false;
        }
        foreach (['attendance', 'scheduling.enabled', 'automation'] as $feature) {
            if (! app(EntitlementService::class)->allows($organization, $feature)) {
                return false;
            }
        }

        return true;
    }

    public function enabledForConversation(Conversation $conversation): bool
    {
        return $this->engine($conversation) === self::ENGINE_V2
            ? $this->enabled($conversation)
            : $this->traditionalEnabled($conversation);
    }

    public function blockReason(Conversation $conversation, ?IntegrationApplication $application = null): ?string
    {
        if (! $conversation->whatsappInstance?->is_active
            || ! in_array($conversation->whatsappInstance?->status, ['connected', 'online'], true)) {
            return 'channel_inactive';
        }
        if ($conversation->assigned_user_id !== null) {
            return 'assigned_to_human';
        }
        if ($this->hasActiveHumanHandoff($conversation)) {
            return 'human_handoff_active';
        }
        if (! $this->accepts($conversation, $application)) {
            foreach (['attendance', 'scheduling.enabled', 'automation'] as $feature) {
                if (! app(EntitlementService::class)->allows($conversation->organization, $feature)) {
                    return 'entitlement_denied';
                }
            }

            return 'automation_disabled';
        }

        return null;
    }

    /**
     * Authorizes read-only interpretation in shadow mode without requiring the
     * tenant to switch its active automation engine to n8n_v2.
     *
     * This deliberately keeps the same tenant, channel, human handoff,
     * commercial, application and entitlement boundaries used by the live
     * automation. It only relaxes the active-engine/configuration requirement,
     * because a shadow interpreter cannot send messages or mutate scheduling.
     */
    public function shadowBlockReason(
        Conversation $conversation,
        ?IntegrationApplication $application = null
    ): ?string {
        $organization = $conversation->organization;
        $instance = $conversation->whatsappInstance;

        if (! $instance?->is_active
            || (int) $instance->organization_id !== (int) $organization->id
            || ! in_array($instance->status, ['connected', 'online'], true)) {
            return 'channel_inactive';
        }
        if ($conversation->assigned_user_id !== null) {
            return 'assigned_to_human';
        }
        if ($this->hasActiveHumanHandoff($conversation)) {
            return 'human_handoff_active';
        }
        if (! $organization->is_active || ! $organization->isCommerciallyAuthorized()) {
            return 'commercial_authorization_denied';
        }
        if (! $application
            || (int) $application->organization_id !== (int) $organization->id
            || ! $application->is_active
            || ($application->expires_at && $application->expires_at->isPast())
            || ! in_array('messages:send', $application->permissions ?? [], true)) {
            return 'integration_application_denied';
        }
        foreach (['attendance', 'scheduling.enabled', 'automation'] as $feature) {
            if (! app(EntitlementService::class)->allows($organization, $feature)) {
                return 'entitlement_denied';
            }
        }

        return null;
    }

    public function hasActiveHumanHandoff(Conversation $conversation): bool
    {
        $handoffFlag = data_get($conversation->metadata, 'guided_scheduling.handoff') === true
            || data_get($conversation->metadata, 'services_context.handoff') === true;

        if (! $handoffFlag) {
            return false;
        }

        // The canonical conversation fields define current ownership. A residual
        // metadata flag from an earlier handoff must not override an explicit
        // transition back to automation.
        return $conversation->assigned_user_id !== null
            || (bool) $conversation->requires_human
            || ! (bool) $conversation->bot_enabled;
    }
}
