<?php

namespace App\Http\Controllers;

use App\Contracts\Messaging\MessagingConnectionProvider;
use App\Exceptions\MessagingConnectionException;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Onboarding\OnboardingManager;
use App\Services\WhatsApp\AutomationSettingsService;
use App\Services\WhatsApp\EvolutionGoConnectionStateService;
use App\Services\WhatsApp\PhoneNumberNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class WhatsAppOnboardingController extends Controller
{
    public function __construct(
        private readonly MessagingConnectionProvider $provider,
        private readonly PhoneNumberNormalizer $phones,
        private readonly OnboardingManager $onboarding,
    ) {}

    public function connect(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);
        $this->assertOrganizationContext($request);
        if ($request->hasHeader('X-Organization-ID')) {
            $request->validate(['confirm_organization' => ['required', 'accepted']]);
        }
        $data = $request->validate([
            'mode' => ['required', 'in:qr,pairing_code'],
            'phone' => ['nullable', 'required_if:mode,pairing_code', 'string', 'max:30'],
            'instance_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255'],
            'intent' => ['nullable', 'in:add,reconnect,resume'],
            'attempt_id' => ['nullable', 'required_if:intent,add', 'uuid'],
        ]);
        if (($data['intent'] ?? null) === 'reconnect') {
            $request->validate(['instance_id' => ['required', 'integer', 'min:1']]);
        }
        if (($data['intent'] ?? null) === 'add') {
            $request->validate(['instance_id' => ['prohibited']]);
        }
        $mode = (string) $data['mode'];
        try {
            $phone = $mode === 'pairing_code' ? $this->phones->normalize((string) ($data['phone'] ?? '')) : null;
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'code' => 'invalid_phone'], 422);
        }

        $correlationId = (string) $request->attributes->get('correlation_id');
        if (! $this->provider->isConfigured()) {
            return response()->json([
                'message' => 'A conexão automática ainda não foi configurada pela equipe da plataforma.',
                'code' => 'configuration', 'correlation_id' => $correlationId,
            ], 503);
        }

        $organization = $request->user()->organization;
        try {
            $this->onboarding->assertProviderAllowed($organization, 'evolution');
        } catch (\RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'code' => 'entitlement'], 403);
        }
        $this->onboarding->channelEvent($organization, $request->user(), 'onboarding.channel_started', 'evolution');
        // A connection may perform several bounded provider requests, not just one.
        $lock = Cache::lock('whatsapp-onboarding:'.$organization->id, max(300, (int) config('services.evolution_go.timeout', 30) * 12));
        if (! $lock->get()) {
            return response()->json([
                'message' => 'Uma tentativa de conexão já está em andamento. Aguarde alguns instantes.',
                'code' => 'connection_in_progress', 'correlation_id' => $correlationId,
            ], 409);
        }

        try {
            // Resolve after acquiring the lock: retries must see the persisted attempt.
            $instance = ($data['intent'] ?? null) === 'add'
                ? $this->newChannelAttempt($organization, $data['attempt_id'], $phone, $data['name'] ?? null)
                : $this->selectedInstance($organization, $data['instance_id'] ?? null);

            return $this->prepare($organization, $mode, $phone, $correlationId, $instance, $data['name'] ?? null);
        } finally {
            $lock->release();
        }
    }

    public function status(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageWhatsappInstances(), 403);
        $this->assertOrganizationContext($request);
        $correlationId = (string) $request->attributes->get('correlation_id');
        $request->validate(['instance_id' => ['nullable', 'integer', 'min:1']]);
        $instance = $this->selectedInstance($request->user()->organization, $request->input('instance_id'));
        if (! $instance || blank($instance->remote_instance_id)) {
            return response()->json(['status' => 'not_created', 'connected' => false, 'correlation_id' => $correlationId]);
        }

        $startedAt = hrtime(true);
        try {
            $status = $this->provider->getConnectionStatus($instance, $correlationId);
            if ($status->connected) {
                $this->markConnected($request->user()->organization, $instance);

                return response()->json(['status' => 'connected', 'connected' => true, 'instance_id' => $instance->id, 'correlation_id' => $correlationId]);
            }

            if ($instance->pairing_expires_at?->isPast() && $instance->status === 'awaiting_pairing') {
                $instance->forceFill(['status' => 'expired'])->save();

                return response()->json([
                    'status' => 'expired', 'connected' => false,
                    'message' => 'O código expirou. Gere um novo código para continuar.',
                    'correlation_id' => $correlationId,
                ]);
            }

            $settings = $instance->settings ?? [];
            $challenge = ($settings['onboarding_mode'] ?? 'qr') === 'qr'
                ? $this->provider->refreshQrCode($instance, $correlationId)->toArray() : [];

            return response()->json([
                'status' => $instance->status, 'connected' => false,
                'correlation_id' => $correlationId, ...$challenge,
            ]);
        } catch (Throwable $exception) {
            $this->logFailure($exception, $request->user()->organization, $instance, 'connection_status', $correlationId, $startedAt);

            if ($instance->pairing_expires_at?->isPast() && $instance->status === 'awaiting_pairing') {
                $instance->forceFill(['status' => 'expired'])->save();

                return response()->json([
                    'status' => 'expired', 'connected' => false,
                    'message' => 'O código expirou. Gere um novo código para continuar.',
                    'correlation_id' => $correlationId,
                ]);
            }

            return response()->json([
                'status' => $instance->status, 'connected' => false,
                'message' => 'Aguardando resposta da conexão do WhatsApp.', 'correlation_id' => $correlationId,
            ]);
        }
    }

    private function prepare(Organization $organization, string $mode, ?string $phone, string $correlationId, ?WhatsappInstance $instance, ?string $name): JsonResponse
    {
        $startedAt = hrtime(true);
        try {
            if ($instance && filled($instance->remote_instance_id)) {
                try {
                    $providerStatus = $this->provider->getConnectionStatus($instance, $correlationId);
                } catch (MessagingConnectionException $statusException) {
                    if (in_array($statusException->category, ['authentication', 'not_found'], true)) {
                        throw $statusException;
                    }
                    $providerStatus = null;
                }
                if ($providerStatus?->connected) {
                    $this->markConnected($organization, $instance);

                    return response()->json([
                        'message' => 'Este canal já está conectado.',
                        'code' => 'already_connected', 'status' => 'connected', 'connected' => true,
                        'instance_id' => $instance->id,
                        'correlation_id' => $correlationId,
                    ]);
                }
                if ($instance->status === 'connected') {
                    $instance->forceFill([
                        'status' => $providerStatus?->ready ? 'awaiting_pairing' : 'disconnected',
                        'last_connected_at' => null,
                    ])->save();
                }
            }
            if (! $instance) {
                $instance = $this->createLocalInstance($organization, $phone, $name);
            }

            if (blank($instance->remote_instance_id)) {
                $settings = $instance->settings ?? [];
                $newAttempt = filled($settings['onboarding_attempt_id'] ?? null);
                if ($newAttempt && ($settings['onboarding_remote_creation_uncertain'] ?? false)) {
                    return $this->uncertainCreation($instance, $correlationId);
                }
                if ($newAttempt) {
                    // Persist before IO: a crash or lost acknowledgement must not trigger blind reprovisioning.
                    $settings['onboarding_remote_creation_uncertain'] = true;
                    $instance->forceFill(['settings' => $settings])->save();
                }
                try {
                    $created = $this->provider->createConnection($instance->instance_key, (string) $instance->api_key, $correlationId);
                } catch (MessagingConnectionException $exception) {
                    if ($newAttempt && in_array($exception->category, ['configuration', 'authentication', 'not_found', 'rate_limit'], true)) {
                        $settings['onboarding_remote_creation_uncertain'] = false;
                        $instance->forceFill(['settings' => $settings])->save();
                    }
                    throw $exception;
                }
                if ($newAttempt) {
                    $settings['onboarding_remote_creation_uncertain'] = false;
                }
                $instance->forceFill(['remote_instance_id' => $created['remote_id'], 'api_key' => $created['token'], 'settings' => $settings])->save();
            }

            $settings = $instance->settings ?? [];
            $settings['onboarding_mode'] = $mode;
            if (blank($settings['onboarding_webhook_secret'] ?? null)) {
                $settings['onboarding_webhook_secret'] = Crypt::encryptString(Str::random(64));
            }
            $webhookSecret = $this->decryptWebhookSecret((string) ($settings['onboarding_webhook_secret'] ?? ''));
            $webhookUrl = route('webhooks.evolution-go.instance', ['instance' => $instance->id, 'secret' => $webhookSecret]);
            $challenge = $mode === 'qr'
                ? $this->provider->requestQrCode($instance, $webhookUrl, $correlationId)
                : $this->provider->requestPairingCode($instance, (string) $phone, $webhookUrl, $correlationId);

            $instance->forceFill([
                'phone_number' => $phone ?: $instance->phone_number, 'status' => 'awaiting_pairing',
                'pairing_expires_at' => $challenge->expiresAt, 'provisioning_error' => null, 'settings' => $settings,
            ])->save();

            Log::info('WhatsApp onboarding challenge prepared.', [
                'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance->id,
                'provider' => $instance->provider, 'operation' => $mode, 'provider_status' => $challenge->providerStatus,
                'correlation_id' => $correlationId, 'duration_ms' => round((hrtime(true) - $startedAt) / 1e6, 2),
            ]);

            return response()->json([
                'message' => $mode === 'qr' ? 'Conexão preparada. Escaneie o QR Code no WhatsApp.' : 'Conexão preparada. Digite o código no WhatsApp.',
                'status' => 'awaiting_pairing', 'mode' => $mode, 'correlation_id' => $correlationId,
                'instance_id' => $instance->id,
                ...$challenge->toArray(),
            ]);
        } catch (Throwable $exception) {
            if ($instance && filled($instance->remote_instance_id)) {
                try {
                    if ($this->provider->getConnectionStatus($instance, $correlationId)->connected) {
                        $this->markConnected($organization, $instance);

                        return response()->json([
                            'message' => 'WhatsApp conectado.', 'status' => 'connected',
                            'connected' => true, 'correlation_id' => $correlationId,
                            'instance_id' => $instance->id,
                        ]);
                    }
                } catch (Throwable) {
                    // Preserve the original provider failure when status is unavailable.
                }
            }
            $instance?->forceFill(['status' => 'error', 'provisioning_error' => $this->diagnosticCode($exception)])->save();
            $this->logFailure($exception, $organization, $instance, $mode, $correlationId, $startedAt);
            $this->onboarding->channelEvent($organization, auth()->user(), 'onboarding.channel_failed', 'evolution', ['instance_id' => $instance?->id, 'error_code' => $this->diagnosticCode($exception)]);
            if ($instance && blank($instance->remote_instance_id) && ($instance->settings['onboarding_remote_creation_uncertain'] ?? false)) {
                return $this->uncertainCreation($instance, $correlationId);
            }
            $safeMessage = $exception instanceof MessagingConnectionException ? $exception->safeMessage() : 'Não foi possível preparar a conexão agora. Tente novamente ou contate o suporte.';

            return response()->json([
                'message' => $safeMessage, 'code' => $exception instanceof MessagingConnectionException ? $exception->category : 'unexpected_error',
                'retryable' => $exception instanceof MessagingConnectionException && $exception->retryable,
                'correlation_id' => $correlationId,
                'instance_id' => $instance?->id,
            ], $this->responseStatus($exception));
        }
    }

    private function assertOrganizationContext(Request $request): void
    {
        $actual = (int) $request->user()?->organization_id;
        abort_unless($actual > 0, 403, 'Selecione uma empresa antes de configurar o WhatsApp.');
        // A screen in another tab can outlive a change of support session. This
        // value is only an assertion, never a selector or grant of tenant access.
        foreach ([$request->input('organization_id')] as $expected) {
            if ($expected === null) {
                continue; // Existing integration clients without UI context remain compatible.
            }
            if (! is_scalar($expected) || ! preg_match('/^[1-9][0-9]*$/', (string) $expected) || (int) $expected !== $actual) {
                abort(response()->json(['code' => 'organization_context_changed',
                    'message' => 'A empresa em uso mudou. Atualize a página e confira a empresa antes de conectar o WhatsApp.'], 409));
            }
        }
    }

    private function latestInstance(Organization $organization): ?WhatsappInstance
    {
        return WhatsappInstance::query()->where('organization_id', $organization->id)
            ->where('provider', 'evolution_go')->where('is_active', true)->latest('id')->first();
    }

    private function uncertainCreation(WhatsappInstance $instance, string $correlationId): JsonResponse
    {
        return response()->json([
            'message' => 'A criação da instância no provider precisa de conferência técnica. Não inicie outro cadastro nem remova sessões; contate o suporte.',
            'code' => 'provisioning_uncertain', 'retryable' => false,
            'instance_id' => $instance->id, 'correlation_id' => $correlationId,
        ], 409);
    }

    private function markConnected(Organization $organization, WhatsappInstance $instance): void
    {
        app(EvolutionGoConnectionStateService::class)->markConnected($instance);
        $this->onboarding->channelEvent($organization, auth()->user(), 'onboarding.channel_connected', 'evolution', ['instance_id' => $instance->id, 'status' => 'connected']);
    }

    private function newChannelAttempt(Organization $organization, string $attemptId, ?string $phone, ?string $name): WhatsappInstance
    {
        $attemptId = Str::lower($attemptId);

        // This short database transaction only reserves a local attempt. No provider IO.
        return DB::transaction(function () use ($organization, $attemptId, $phone, $name) {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $existing = WhatsappInstance::query()->where('organization_id', $organization->id)
                ->where('provider', 'evolution_go')->where('settings->onboarding_attempt_id', $attemptId)
                ->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->is_active, 409, 'Esta tentativa foi desativada. Inicie um novo cadastro.');

                return $existing;
            }

            return $this->createLocalInstance($organization, $phone, $name, $attemptId);
        });
    }

    private function selectedInstance(Organization $organization, mixed $instanceId): ?WhatsappInstance
    {
        if ($instanceId === null || $instanceId === '') {
            return $this->latestInstance($organization);
        }

        return WhatsappInstance::query()
            ->where('organization_id', $organization->id)
            ->where('provider', 'evolution_go')
            ->where('is_active', true)
            ->findOrFail((int) $instanceId);
    }

    private function createLocalInstance(Organization $organization, ?string $phone, ?string $name, ?string $attemptId = null): WhatsappInstance
    {
        $settings = AutomationSettingsService::defaultSettings();
        $settings['driver'] = 'evolution_go_native';
        $settings['onboarding_webhook_secret'] = Crypt::encryptString(Str::random(64));
        if ($attemptId !== null) {
            $settings['onboarding_attempt_id'] = $attemptId;
        }

        return WhatsappInstance::query()->create([
            'organization_id' => $organization->id, 'name' => trim($name ?? '') !== '' ? trim($name) : 'WhatsApp principal', 'provider' => 'evolution_go',
            'instance_key' => 'org-'.$organization->id.'-'.Str::lower(Str::random(10)),
            'base_url' => rtrim((string) config('services.evolution_go.base_url'), '/'), 'api_key' => Str::random(64),
            'phone_number' => $phone, 'status' => 'creating', 'settings' => $settings, 'is_active' => true,
        ]);
    }

    private function logFailure(Throwable $exception, Organization $organization, ?WhatsappInstance $instance, string $operation, string $correlationId, int $startedAt): void
    {
        Log::error('WhatsApp onboarding provider operation failed.', [
            'organization_id' => $organization->id, 'whatsapp_instance_id' => $instance?->id,
            'provider' => $instance?->provider ?? 'evolution_go', 'operation' => $exception instanceof MessagingConnectionException ? $exception->operation : $operation,
            'http_status' => $exception instanceof MessagingConnectionException ? $exception->httpStatus : null,
            'provider_error' => $exception::class, 'provider_code' => $exception instanceof MessagingConnectionException ? $exception->providerCode : null,
            'provider_message' => $exception instanceof MessagingConnectionException ? $exception->providerMessage : null,
            'error_category' => $exception instanceof MessagingConnectionException ? $exception->category : 'unexpected_error',
            'correlation_id' => $correlationId, 'duration_ms' => round((hrtime(true) - $startedAt) / 1e6, 2), 'timestamp' => now()->toIso8601String(),
        ]);
    }

    private function diagnosticCode(Throwable $exception): string
    {
        return $exception instanceof MessagingConnectionException
            ? implode(':', array_filter([$exception->category, $exception->operation, $exception->httpStatus, $exception->providerCode]))
            : 'unexpected_error';
    }

    private function responseStatus(Throwable $exception): int
    {
        if (! $exception instanceof MessagingConnectionException) {
            return 502;
        }

        return match ($exception->category) {
            'conflict' => 409, 'rate_limit' => 429, 'configuration' => 503, default => 502
        };
    }

    private function decryptWebhookSecret(string $encrypted): string
    {
        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return $encrypted;
        }
    }
}
