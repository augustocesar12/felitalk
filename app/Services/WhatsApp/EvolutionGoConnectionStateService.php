<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappInstance;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class EvolutionGoConnectionStateService
{
    public function __construct(private readonly EvolutionGoProvisioningService $provider) {}

    public function markConnected(WhatsappInstance $instance): void
    {
        // Query the authenticated provider, never trust a phone supplied by the browser/webhook.
        $verifiedPhone = null;
        try {
            $verifiedPhone = $this->provider->connectedPhoneNumber($instance);
        } catch (Throwable $exception) {
            Log::warning('Evolution Go connected phone could not be synchronized.', [
                'whatsapp_instance_id' => $instance->id, 'exception' => $exception::class,
            ]);
        }

        DB::transaction(function () use ($instance, $verifiedPhone) {
            $current = WhatsappInstance::query()->where('organization_id', $instance->organization_id)
                ->whereKey($instance->id)->lockForUpdate()->firstOrFail();
            if (! $current->is_active) {
                return;
            }
            $settings = $current->settings ?? [];
            $phone = $current->phone_number;
            if ($verifiedPhone !== null) {
                $different = filled($phone) && PhoneNumber::normalize($phone) !== $verifiedPhone;
                $newMismatch = $different && (! ($settings['evolution_phone_identity_mismatch'] ?? false)
                    || ($settings['evolution_connected_phone_number'] ?? null) !== $verifiedPhone);
                $settings['evolution_connected_phone_number'] = $verifiedPhone;
                $settings['evolution_phone_verified_at'] = now()->toIso8601String();
                $settings['evolution_phone_identity_mismatch'] = $different;
                // Even an apparently empty channel can receive an inbound concurrently.
                // Never change an established identity on the basis of a history count.
                if (blank($phone)) {
                    $phone = $verifiedPhone;
                }
                if ($newMismatch) {
                    Log::warning('Evolution Go channel identity requires review; history preserved.', [
                        'organization_id' => $current->organization_id, 'whatsapp_instance_id' => $current->id,
                    ]);
                }
            }
            $current->forceFill([
                'status' => 'connected', 'last_connected_at' => now(), 'pairing_expires_at' => null,
                'provisioning_error' => ($settings['evolution_phone_identity_mismatch'] ?? false) ? 'channel_identity_mismatch' : null,
                'phone_number' => $phone, 'settings' => $settings,
            ])->save();
            $instance->setRawAttributes($current->getAttributes(), true);
        });
    }
}
