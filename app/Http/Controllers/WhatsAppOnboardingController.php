<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\AutomationSettingsService;
use App\Services\WhatsApp\EvolutionGoProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppOnboardingController extends Controller
{
    public function __construct(private readonly EvolutionGoProvisioningService $evolutionGo) {}

    public function connect(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $data = $request->validate([
            'mode' => ['required', 'in:qr,pairing_code'],
            'phone' => ['nullable', 'required_if:mode,pairing_code', 'string', 'max:30'],
        ]);
        $mode = $data['mode'];
        $phone = $this->normalizePhone((string) ($data['phone'] ?? ''));

        if ($mode === 'pairing_code' && (strlen($phone) < 12 || strlen($phone) > 15)) {
            return response()->json(['message' => 'Informe o telefone com DDD. Exemplo: (11) 99999-9999.'], 422);
        }

        if (! $this->evolutionGo->isConfigured()) {
            return response()->json(['message' => 'A conexao automatica ainda nao foi configurada pela equipe da plataforma.'], 503);
        }

        $organization = $request->user()->organization;
        $instance = $this->pendingInstance($organization);

        try {
            if (! $instance) {
                $instance = $this->createLocalInstance($organization, $phone ?: null);
                $created = $this->evolutionGo->create(
                    $instance->instance_key,
                    (string) $instance->api_key
                );

                $remoteId = $created['remote_id'] ?? null;
                $remoteToken = $created['token'] ?? null;

                if (! $remoteId || ! $remoteToken) {
                    throw new \RuntimeException(
                        'Evolution Go nao retornou o ID remoto e/ou token da instancia.'
                    );
                }

                $instance->forceFill([
                    'remote_instance_id' => $remoteId,
                    'api_key' => $remoteToken,
                ])->save();
            } else {
                $instance->forceFill([
                    'phone_number' => $phone ?: $instance->phone_number,
                    'provisioning_error' => null,
                ])->save();
            }

            $settings = $instance->settings ?? [];
            $webhookSecret = $this->decryptWebhookSecret((string) ($settings['onboarding_webhook_secret'] ?? ''));
            $webhookUrl = route('webhooks.evolution-go.instance', [
                'instance' => $instance->id,
                'secret' => $webhookSecret,
            ]);
            $pairing = $mode === 'qr'
                ? $this->evolutionGo->connectWithQr($instance, $webhookUrl)
                : $this->evolutionGo->connect($instance, $phone, $webhookUrl);

            $instance->forceFill([
                'status' => 'awaiting_pairing',
                'pairing_expires_at' => now()->addMinutes(5),
                'provisioning_error' => null,
            ])->save();
            $this->updateOrganizationOnboarding($organization, 'awaiting_whatsapp_pairing');

            return response()->json([
                'message' => $mode === 'qr'
                    ? 'Conexão preparada. Escaneie o QR Code no WhatsApp.'
                    : 'Conexão preparada. Digite o código no WhatsApp.',
                'status' => $instance->status,
                'mode' => $mode,
                ...$pairing,
            ]);
        } catch (Throwable $exception) {
            $instance?->forceFill([
                'status' => 'error',
                'provisioning_error' => $exception->getMessage(),
            ])->save();

            Log::error('Automatic Evolution Go onboarding failed.', [
                'organization_id' => $organization->id,
                'whatsapp_instance_id' => $instance?->id,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => 'Nao foi possivel preparar a conexao agora. Tente novamente ou contate o suporte.',
            ], 502);
        }
    }

    public function status(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);

        $instance = WhatsappInstance::query()
            ->where('organization_id', $request->user()->organization_id)
            ->where('provider', 'evolution_go')
            ->whereNotNull('remote_instance_id')
            ->latest('id')
            ->first();

        if (! $instance) {
            return response()->json(['status' => 'pending', 'connected' => false]);
        }

        try {
            $status = $this->evolutionGo->status($instance);

            if ($status['connected']) {
                $instance->forceFill([
                    'status' => 'connected',
                    'last_connected_at' => now(),
                    'pairing_expires_at' => null,
                    'provisioning_error' => null,
                ])->save();
                $this->updateOrganizationOnboarding($request->user()->organization, 'completed');
            }

            $pairing = $status['connected'] ? [] : $this->evolutionGo->qrCode($instance);

            return response()->json([
                'status' => $instance->fresh()->status,
                'connected' => $status['connected'],
                ...$pairing,
            ]);
        } catch (Throwable $exception) {
            return response()->json([
                'status' => $instance->status,
                'connected' => false,
                'message' => 'Aguardando resposta da conexao do WhatsApp.',
            ]);
        }
    }

    private function pendingInstance(Organization $organization): ?WhatsappInstance
    {
        return WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('provider', 'evolution_go')
            ->whereNotNull('remote_instance_id')
            ->whereIn('status', ['pending', 'provisioning', 'awaiting_pairing', 'disconnected', 'error'])
            ->latest('id')
            ->first();
    }

    private function createLocalInstance(Organization $organization, ?string $phone): WhatsappInstance
    {
        $token = Str::random(64);
        $webhookSecret = Str::random(64);
        $name = 'org-'.$organization->id.'-'.Str::lower(Str::random(10));
        $settings = AutomationSettingsService::defaultSettings();
        $settings['driver'] = 'evolution_go_native';
        $settings['onboarding_webhook_secret'] = Crypt::encryptString($webhookSecret);

        return WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'WhatsApp principal',
            'provider' => 'evolution_go',
            'instance_key' => $name,
            'base_url' => rtrim((string) config('services.evolution_go.base_url'), '/'),
            'api_key' => $token,
            'phone_number' => $phone,
            'status' => 'provisioning',
            'settings' => $settings,
            'is_active' => true,
        ]);
    }

    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        return $digits;
    }

    private function decryptWebhookSecret(string $encrypted): string
    {
        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return $encrypted;
        }
    }

    private function updateOrganizationOnboarding(Organization $organization, string $status): void
    {
        $settings = $organization->settings ?? [];
        $settings['onboarding_status'] = $status;
        $settings['onboarding_updated_at'] = now()->toIso8601String();
        $organization->forceFill(['settings' => $settings])->save();
    }
}
