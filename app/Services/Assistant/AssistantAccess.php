<?php

namespace App\Services\Assistant;

use App\Models\AssistantChannel;
use App\Models\AssistantMessage;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Billing\CommercialEntitlementService;
use Illuminate\Support\Facades\DB;

final class AssistantAccess
{
    public function entitled(Organization $organization): bool
    {
        if (! config('assistant.enabled') || ! in_array((int) $organization->id, config('assistant.allowed_organizations', []), true)
            || ! $organization->is_active || $organization->licensing_status !== 'licensed'
            || ! in_array($organization->provisioning_status, ['provisioned', 'legacy_provisioned'], true)
            || (($organization->settings['feature_entitlements'] ?? [])['assistant.enabled'] ?? null) === false) {
            return false;
        }
        // Use the synchronized ERPRO snapshot, never a local grant or an attendance entitlement.
        $license = $organization->license()->first();

        return $license !== null && ($license->snapshot['valid'] ?? false) === true
            && $license->valid_until?->isFuture() === true
            && app(CommercialEntitlementService::class)->entitlement($license, 'assistant.enabled') === true;
    }

    public function configuration(int $organizationId, AssistantChannel $channel, bool $requireEnabled = true): ?object
    {
        $organization = Organization::query()->find($organizationId);
        if (! $organization || ! $this->entitled($organization) || ! $this->usableChannel($channel)
            || ($channel->mode === 'dedicated' && (int) $channel->organization_id !== $organizationId)) {
            return null;
        }

        return DB::table('assistant_configurations as c')
            ->join('assistant_workspaces as w', 'w.id', '=', 'c.assistant_workspace_id')
            ->where('c.organization_id', $organizationId)
            ->where('c.assistant_channel_id', $channel->id)
            ->where('w.organization_id', $organizationId)
            ->where('w.is_active', true)
            ->when($requireEnabled, fn ($q) => $q->where('c.enabled', true))
            ->select('c.*')->first();
    }

    public function usableChannel(AssistantChannel $channel): bool
    {
        return $channel->is_active && $channel->status === 'connected'
            && filled($channel->remote_instance_id) && filled($channel->provider_token) && filled($channel->bot_jid)
            && (($channel->mode === 'shared' && $channel->organization_id === null)
                || ($channel->mode === 'dedicated' && config('assistant.dedicated_enabled') && $channel->organization_id !== null))
            && ! WhatsappInstance::withoutGlobalScopes()->where(function ($query) use ($channel) {
                $query->where('remote_instance_id', $channel->remote_instance_id)->orWhere('instance_key', $channel->remote_instance_id);
            })->exists();
    }

    public function link(int $organizationId, int $channelId, string $sender): ?object
    {
        return DB::table('assistant_user_links')->where([
            'organization_id' => $organizationId, 'assistant_channel_id' => $channelId,
            'sender_jid' => $sender, 'is_active' => true,
        ])->first();
    }

    public function group(int $organizationId, int $channelId, string $chat): bool
    {
        return DB::table('assistant_groups')->where([
            'organization_id' => $organizationId, 'assistant_channel_id' => $channelId,
            'chat_jid' => $chat, 'is_active' => true,
        ])->exists();
    }

    public function actor(AssistantMessage $message, AssistantChannel $channel): ?object
    {
        if ((int) $message->assistant_channel_id !== (int) $channel->id || ! $message->organization_id) {
            return null;
        }
        $config = $this->configuration((int) $message->organization_id, $channel);
        if (! $config || (int) $config->assistant_workspace_id !== (int) $message->assistant_workspace_id
            || ($message->is_group && ! $this->group((int) $message->organization_id, $channel->id, $message->chat_jid))) {
            return null;
        }

        if (! $message->is_group) {
            $choices = app(AssistantIngress::class)->choices($channel, $message->sender_jid);
            if (! isset($choices[(int) $message->organization_id])) {
                return null;
            }
            if (count($choices) > 1 && ! DB::table('assistant_sessions')->where([
                'assistant_channel_id' => $channel->id, 'sender_jid' => $message->sender_jid,
                'organization_id' => $message->organization_id,
            ])->where('expires_at', '>', now())->exists()) {
                return null;
            }
        }

        return $this->link((int) $message->organization_id, $channel->id, $message->sender_jid);
    }
}
