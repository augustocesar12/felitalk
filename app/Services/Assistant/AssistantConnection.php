<?php

namespace App\Services\Assistant;

use App\Models\AssistantChannel;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AssistantConnection
{
    public function __construct(private EvolutionGoProvisioningService $provider) {}

    public function webhook(AssistantChannel $channel): string
    {
        return rtrim((string) config('assistant.webhook_base_url'), '/').route('webhooks.assistant', ['channel' => $channel->public_id], false);
    }

    public function assertSeparate(AssistantChannel $channel, ?string $phone = null): void
    {
        $remote = $channel->remote_instance_id;
        if (filled($remote) && WhatsappInstance::query()->where(fn ($q) => $q->where('remote_instance_id', $remote)->orWhere('instance_key', $remote))->exists()) {
            throw ValidationException::withMessages(['channel' => 'Instância já utilizada pelo atendimento.']);
        }
        if ($phone) {
            foreach (WhatsappInstance::query()->cursor() as $instance) {
                if (PhoneNumber::normalize($instance->displayPhoneNumber()) === $phone) {
                    throw ValidationException::withMessages(['channel' => 'Número já utilizado pelo atendimento.']);
                }
            }
            if (AssistantChannel::query()->where('bot_jid', $phone.'@s.whatsapp.net')->where('id', '!=', $channel->id ?? 0)->exists()) {
                throw ValidationException::withMessages(['channel' => 'Número já utilizado por outro canal do assistente.']);
            }
        }
    }

    public function refresh(AssistantChannel $channel): bool
    {
        $this->assertSeparate($channel);
        $status = $this->provider->getConnectionStatus($channel->providerInstance());
        $phone = $status->connected ? $this->provider->connectedPhoneNumber($channel->providerInstance()) : null;
        if (! $phone) {
            $channel->update(['status' => 'awaiting_pairing', 'is_active' => false]);

            return false;
        }
        $this->assertSeparate($channel, $phone);
        $channel->fill(['bot_jid' => $phone.'@s.whatsapp.net', 'status' => 'connected', 'is_active' => true])->save();

        return true;
    }

    public function dedicated(int $organization): AssistantChannel
    {
        abort_unless(config('assistant.dedicated_enabled'), 403);
        $lock = Cache::lock('assistant:provision:'.$organization, 180);
        abort_unless($lock->get(), 409);
        try {
            $channel = AssistantChannel::query()->firstOrCreate(['organization_id' => $organization], [
                'public_id' => (string) Str::uuid(), 'mode' => 'dedicated',
                'name' => 'assistant-org-'.$organization.'-'.Str::random(8), 'status' => 'not_configured',
            ]);
            abort_unless($channel->mode === 'dedicated', 409);
            if ($channel->remote_instance_id) {
                return $channel;
            }
            if ($channel->status !== 'not_configured') {
                throw ValidationException::withMessages(['channel' => 'Criação anterior sem confirmação. Operador deve verificar o Evolution antes de tentar novamente.']);
            }
            $channel->update(['status' => 'provisioning']);
            try {
                $result = $this->provider->createConnection($channel->name, Str::random(64));
                $channel->update(['provider_token' => $result['token'], 'remote_instance_id' => $result['remote_id'], 'status' => 'awaiting_pairing']);
                $this->assertSeparate($channel);
            } catch (\Throwable $exception) {
                $channel->update(['status' => 'provisioning_uncertain', 'is_active' => false]);
                throw ValidationException::withMessages(['channel' => 'Não foi possível confirmar a criação. Solicite revisão técnica antes de repetir.']);
            }

            return $channel;
        } finally {
            $lock->release();
        }
    }

    public function qr(AssistantChannel $channel): string
    {
        $this->assertSeparate($channel);
        $qr = $this->provider->requestQrCode($channel->providerInstance(), $this->webhook($channel))->qrPayload;
        if (! is_string($qr) || strlen($qr) > 500000 || preg_match('/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/D', $qr) !== 1) {
            throw ValidationException::withMessages(['channel' => 'QR não disponível em formato seguro.']);
        }

        return $qr;
    }
}
