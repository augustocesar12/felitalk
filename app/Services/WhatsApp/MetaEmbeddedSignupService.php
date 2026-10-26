<?php

namespace App\Services\WhatsApp;

use App\Models\MetaEmbeddedSignupSetting;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class MetaEmbeddedSignupService
{
    public function setting(): ?MetaEmbeddedSignupSetting
    {
        return MetaEmbeddedSignupSetting::active();
    }

    public function publicConfiguration(): array
    {
        $setting = $this->setting();

        if (! $setting?->isReady()) {
            throw new RuntimeException('A conexão direta com a Meta ainda não foi habilitada pela plataforma.');
        }

        return [
            'app_id' => $setting->app_id,
            'configuration_id' => $setting->configuration_id,
            'graph_version' => $setting->graph_version,
        ];
    }

    public function test(MetaEmbeddedSignupSetting $setting): array
    {
        $response = Http::acceptJson()->connectTimeout(10)->timeout(20)
            ->withToken($setting->app_id.'|'.$setting->app_secret)
            ->get($this->endpoint($setting, '/'.$setting->app_id), ['fields' => 'id,name']);

        if (! $response->successful()) {
            throw new RuntimeException($this->apiError($response->json(), 'A Meta recusou as credenciais do aplicativo.'));
        }

        return (array) $response->json();
    }

    /**
     * Registers the platform's own WhatsApp number for the Meta technical review.
     * This is intentionally separate from tenant instances created by Embedded Signup.
     */
    public function requestPlatformPhoneVerification(
        MetaEmbeddedSignupSetting $setting,
        string $wabaId,
        string $phoneNumberId,
        string $method
    ): array {
        [$request, $phone] = $this->resolvePlatformPhone($setting, $wabaId, $phoneNumberId);
        $method = strtoupper($method);

        $response = $request->post($this->endpoint($setting, '/'.$phoneNumberId.'/request_code'), [
            'code_method' => $method,
            'locale' => 'pt_BR',
        ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->apiError($response->json(), 'A Meta não conseguiu enviar o código de verificação.'));
        }

        $setting->forceFill([
            'platform_waba_id' => $wabaId,
            'platform_phone_number_id' => $phoneNumberId,
            'platform_phone_number' => preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? '')),
            'platform_verified_name' => $phone['verified_name'] ?? null,
            'platform_quality_rating' => $phone['quality_rating'] ?? null,
            'platform_code_verification_status' => $phone['code_verification_status'] ?? null,
            'platform_phone_last_status' => 'verification_pending',
            'platform_phone_last_message' => 'Código solicitado por '.($method === 'VOICE' ? 'ligação' : 'SMS').'.',
        ])->save();

        return $phone;
    }

    public function registerPlatformPhone(
        MetaEmbeddedSignupSetting $setting,
        string $wabaId,
        string $phoneNumberId,
        string $twoStepPin,
        ?string $verificationCode = null,
    ): array {
        [$request, $phone] = $this->resolvePlatformPhone($setting, $wabaId, $phoneNumberId);

        if (filled($verificationCode)) {
            $verification = $request->post($this->endpoint($setting, '/'.$phoneNumberId.'/verify_code'), [
                'code' => $verificationCode,
            ]);

            if (! $verification->successful()) {
                throw new RuntimeException($this->apiError($verification->json(), 'A Meta recusou o código de verificação informado.'));
            }
        }

        $registration = $request->post($this->endpoint($setting, '/'.$phoneNumberId.'/register'), [
            'messaging_product' => 'whatsapp',
            'pin' => $twoStepPin,
        ]);

        if (! $registration->successful()) {
            throw new RuntimeException($this->apiError($registration->json(), 'A Meta não conseguiu registrar o número na Cloud API.'));
        }

        $subscription = $request->post($this->endpoint($setting, '/'.$wabaId.'/subscribed_apps'));
        if (! $subscription->successful()) {
            throw new RuntimeException($this->apiError($subscription->json(), 'O número foi registrado, mas não foi possível assinar os webhooks da WABA.'));
        }

        $setting->forceFill([
            'platform_waba_id' => $wabaId,
            'platform_phone_number_id' => $phoneNumberId,
            'platform_phone_number' => preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? '')),
            'platform_verified_name' => $phone['verified_name'] ?? null,
            'platform_quality_rating' => $phone['quality_rating'] ?? null,
            'platform_code_verification_status' => filled($verificationCode)
                ? 'VERIFIED'
                : ($phone['code_verification_status'] ?? null),
            'platform_two_step_pin' => $twoStepPin,
            'platform_phone_registered_at' => now(),
            'platform_phone_last_status' => 'success',
            'platform_phone_last_message' => 'Número registrado e webhook assinado com sucesso.',
        ])->save();

        return $phone;
    }

    private function resolvePlatformPhone(
        MetaEmbeddedSignupSetting $setting,
        string $wabaId,
        string $phoneNumberId
    ): array {
        if (! $setting->isReady()) {
            throw new RuntimeException('Complete e salve as credenciais do aplicativo antes de cadastrar o número.');
        }

        if (blank($setting->system_user_token)) {
            throw new RuntimeException('Informe um System User Token com acesso ao WhatsApp antes de cadastrar o número.');
        }

        $request = $this->authorizedRequest($setting->system_user_token);

        if (filled($setting->business_id)) {
            $ownedWabas = $request->get($this->endpoint($setting, '/'.$setting->business_id.'/owned_whatsapp_business_accounts'), [
                'fields' => 'id,name',
                'limit' => 100,
            ]);

            if (! $ownedWabas->successful()) {
                throw new RuntimeException($this->apiError($ownedWabas->json(), 'Não foi possível confirmar as contas WhatsApp pertencentes ao portfólio da plataforma.'));
            }

            $isOwned = collect($ownedWabas->json('data', []))
                ->contains(fn ($waba) => is_array($waba) && (string) ($waba['id'] ?? '') === $wabaId);

            if (! $isOwned) {
                throw new RuntimeException('A WABA informada não pertence ao Business Portfolio configurado para a plataforma.');
            }
        }

        $phonesResponse = $request->get($this->endpoint($setting, '/'.$wabaId.'/phone_numbers'), [
            'fields' => 'id,display_phone_number,verified_name,quality_rating,code_verification_status',
            'limit' => 100,
        ]);

        if (! $phonesResponse->successful()) {
            throw new RuntimeException($this->apiError($phonesResponse->json(), 'Não foi possível consultar os números da WABA informada.'));
        }

        $phone = collect($phonesResponse->json('data', []))
            ->first(fn ($item) => is_array($item) && (string) ($item['id'] ?? '') === $phoneNumberId);

        if (! is_array($phone)) {
            throw new RuntimeException('O Phone Number ID informado não pertence à WABA selecionada.');
        }

        return [$request, $phone];
    }

    public function connect(Organization $organization, array $payload): WhatsappInstance
    {
        $setting = $this->setting();

        if (! $setting?->isReady()) {
            throw new RuntimeException('A conexão direta com a Meta ainda não foi habilitada pela plataforma.');
        }

        $tokenResponse = Http::acceptJson()->connectTimeout(10)->timeout(25)
            ->get($this->endpoint($setting, '/oauth/access_token'), [
                'client_id' => $setting->app_id,
                'client_secret' => $setting->app_secret,
                'code' => $payload['code'],
            ]);

        if (! $tokenResponse->successful() || blank($tokenResponse->json('access_token'))) {
            throw new RuntimeException($this->apiError($tokenResponse->json(), 'Não foi possível concluir a autorização com a Meta.'));
        }

        $accessToken = (string) $tokenResponse->json('access_token');
        $wabaId = (string) $payload['waba_id'];
        $connectionMode = (string) $payload['connection_mode'];
        $name = trim($payload['name'] ?? '');
        $phoneNumberId = (string) ($payload['phone_number_id'] ?? '');
        $request = $this->authorizedRequest($accessToken);

        $phones = $this->authorizedPhones($request, $setting, $wabaId, $connectionMode);
        if ($phoneNumberId !== '') {
            $phone = collect($phones)->first(fn ($item) => (string) ($item['id'] ?? '') === $phoneNumberId);
            if (! is_array($phone)) {
                throw new RuntimeException('O telefone selecionado não pertence à conta WhatsApp autorizada.');
            }
        } else {
            $businessAppPhones = collect($phones)->filter(fn ($item) => ($item['is_on_biz_app'] ?? false) === true)->values();
            $hasBusinessAppSignal = collect($phones)->contains(fn ($item) => array_key_exists('is_on_biz_app', $item));
            $candidates = $hasBusinessAppSignal ? $businessAppPhones : collect($phones);
            if ($candidates->count() !== 1) {
                throw new RuntimeException('Não foi possível identificar um único telefone do WhatsApp Business App. Selecione o número na Meta e tente novamente.');
            }
            $phone = $candidates->first();
            $phoneNumberId = (string) $phone['id'];
        }

        return Cache::lock('meta-phone:'.$phoneNumberId, 90)->block(15, function () use (
            $organization, $setting, $tokenResponse, $accessToken, $wabaId, $phoneNumberId, $phone, $connectionMode, $request, $name
        ) {
            $existing = WhatsappInstance::query()
                ->where('provider', 'whatsapp_cloud_api')
                ->get()
                ->first(fn (WhatsappInstance $instance) => $instance->cloudApiPhoneNumberId() === $phoneNumberId);

            if ($existing && $existing->organization_id !== $organization->id) {
                throw new RuntimeException('Este telefone já está conectado a outra empresa no FeliTalk.');
            }

            if ($existing) {
                $savedPhone = preg_replace('/\D+/', '', (string) $existing->phone_number);
                $authorizedPhone = preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? ''));
                if ($savedPhone !== '' && $authorizedPhone !== $savedPhone) {
                    throw new RuntimeException('A autorização retornou outro número para este canal. O histórico foi preservado; revise a conta selecionada na Meta.');
                }
                if ($existing->isMetaManagedCloudApi()
                    && ($existing->settings['cloud_api_connection_mode'] ?? $connectionMode) !== $connectionMode) {
                    throw new RuntimeException('Mantenha o modo de conexão original ao renovar a autorização deste canal.');
                }
            }

            $twoStepPin = null;
            $alreadyRegistered = $existing?->isMetaManagedCloudApi()
                && filled($existing->settings['cloud_api_connected_at'] ?? null);
            if ($connectionMode === 'cloud_api' && ! $alreadyRegistered) {
                $twoStepPin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
                $registration = $request->post($this->endpoint($setting, '/'.$phoneNumberId.'/register'), [
                    'messaging_product' => 'whatsapp',
                    'pin' => $twoStepPin,
                ]);
                if (! $registration->successful()) {
                    throw new RuntimeException($this->apiError($registration->json(), 'A Meta autorizou a conta, mas não conseguiu registrar o telefone. Reinicie a conexão e confira a verificação do número.'));
                }
            }

            $subscribe = $request->post($this->endpoint($setting, '/'.$wabaId.'/subscribed_apps'));
            if (! $subscribe->successful()) {
                throw new RuntimeException($this->apiError($subscribe->json(), 'Não foi possível assinar os webhooks da conta WhatsApp.'));
            }

            return DB::transaction(function () use ($organization, $existing, $setting, $tokenResponse, $accessToken, $wabaId, $phoneNumberId, $phone, $twoStepPin, $connectionMode, $name) {
                $instance = $existing ?: new WhatsappInstance;
                $currentSettings = array_merge(AutomationSettingsService::defaultSettings(), $instance->settings ?? []);
                $currentSettings['cloud_api_access_token'] = 'enc::'.Crypt::encryptString($accessToken);
                $currentSettings['cloud_api_phone_number_id'] = $phoneNumberId;
                $currentSettings['cloud_api_business_account_id'] = $wabaId;
                $currentSettings['cloud_api_verify_token'] = $setting->verify_token;
                $currentSettings['cloud_api_app_secret'] = 'enc::'.Crypt::encryptString($setting->app_secret);
                $currentSettings['cloud_api_webhook_url'] = route('webhooks.whatsapp-cloud-api');
                $currentSettings['cloud_api_version'] = $setting->graph_version;
                $currentSettings['cloud_api_connection_mode'] = $connectionMode;
                $currentSettings['cloud_api_authorization_flow'] = 'embedded_signup';
                $currentSettings['cloud_api_verified_name'] = $phone['verified_name'] ?? null;
                $currentSettings['cloud_api_quality_rating'] = $phone['quality_rating'] ?? null;
                $currentSettings['cloud_api_code_verification_status'] = $phone['code_verification_status'] ?? null;
                $currentSettings['cloud_api_connected_at'] = now()->toIso8601String();
                if ($twoStepPin !== null) {
                    $currentSettings['cloud_api_two_step_pin'] = 'enc::'.Crypt::encryptString($twoStepPin);
                } elseif ($connectionMode === 'coexistence') {
                    unset($currentSettings['cloud_api_two_step_pin']);
                }
                $currentSettings['cloud_api_token_expires_at'] = $tokenResponse->json('expires_in')
                    ? now()->addSeconds((int) $tokenResponse->json('expires_in'))->toIso8601String()
                    : null;

                $instance->forceFill([
                    'organization_id' => $organization->id,
                    'name' => $instance->exists ? $instance->name : ($name !== '' ? $name : 'WhatsApp Meta · '.($phone['verified_name'] ?? 'Principal')),
                    'provider' => 'whatsapp_cloud_api',
                    'instance_key' => $instance->exists ? $instance->instance_key : 'meta-'.Str::lower(Str::random(16)),
                    'base_url' => 'https://graph.facebook.com',
                    'api_key' => '',
                    'phone_number' => preg_replace('/\D+/', '', (string) ($phone['display_phone_number'] ?? '')),
                    'status' => 'connected',
                    'provisioning_error' => null,
                    'settings' => $currentSettings,
                    'is_active' => true,
                    'last_connected_at' => now(),
                ])->save();

                // Deprecated compatibility mirror. The authoritative onboarding state is
                // organization_onboardings and is not completed by channel connection alone.
                $organizationSettings = $organization->settings ?? [];
                $organizationSettings['onboarding_status'] = 'completed';
                $organizationSettings['onboarding_provider'] = 'whatsapp_cloud_api';
                $organizationSettings['onboarding_updated_at'] = now()->toIso8601String();
                $organization->forceFill(['settings' => $organizationSettings])->save();

                return $instance;
            });
        });
    }

    private function authorizedPhones(PendingRequest $request, MetaEmbeddedSignupSetting $setting, string $wabaId, string $connectionMode): array
    {
        $phones = [];
        $after = null;
        $seenCursors = [];
        do {
            $params = [
                'fields' => $connectionMode === 'coexistence'
                    ? 'id,display_phone_number,verified_name,quality_rating,code_verification_status,is_on_biz_app'
                    : 'id,display_phone_number,verified_name,quality_rating,code_verification_status',
                'limit' => 100,
            ];
            if ($after !== null) {
                $params['after'] = $after;
            }
            $response = $request->get($this->endpoint($setting, '/'.$wabaId.'/phone_numbers'), $params);
            if (! $response->successful() && $connectionMode === 'coexistence'
                && (int) $response->json('error.code') === 100
                && str_contains((string) $response->json('error.message'), 'is_on_biz_app')) {
                $params['fields'] = 'id,display_phone_number,verified_name,quality_rating,code_verification_status';
                $response = $request->get($this->endpoint($setting, '/'.$wabaId.'/phone_numbers'), $params);
            }
            if (! $response->successful()) {
                throw new RuntimeException($this->apiError($response->json(), 'Não foi possível consultar os telefones autorizados.'));
            }
            foreach ($response->json('data', []) as $phone) {
                if (is_array($phone) && filled($phone['id'] ?? null)) {
                    $phones[] = $phone;
                }
            }
            $next = $response->json('paging.cursors.after');
            $after = filled($response->json('paging.next')) && is_string($next) ? $next : null;
            if ($after !== null && (isset($seenCursors[$after]) || count($seenCursors) >= 20)) {
                throw new RuntimeException('A conta possui muitos telefones para identificar com segurança o número conectado.');
            }
            if ($after !== null) {
                $seenCursors[$after] = true;
            }
        } while ($after !== null);

        return $phones;
    }

    public function disconnect(WhatsappInstance $instance): void
    {
        $settings = $instance->settings ?? [];
        unset($settings['cloud_api_access_token'], $settings['cloud_api_token_expires_at'], $settings['cloud_api_two_step_pin']);
        $settings['cloud_api_disconnected_at'] = now()->toIso8601String();

        $instance->forceFill([
            'settings' => $settings,
            'status' => 'disconnected',
            'is_active' => false,
        ])->save();
    }

    private function authorizedRequest(string $token): PendingRequest
    {
        return Http::withToken($token)->acceptJson()->asJson()->connectTimeout(10)->timeout(25);
    }

    private function endpoint(MetaEmbeddedSignupSetting $setting, string $path): string
    {
        return 'https://graph.facebook.com/'.trim($setting->graph_version, '/').$path;
    }

    private function apiError(mixed $payload, string $fallback): string
    {
        return is_array($payload) && is_string(data_get($payload, 'error.message'))
            ? $fallback.' '.$payload['error']['message']
            : $fallback;
    }
}
