<?php

namespace App\Services\Payments;

use App\Models\Department;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class PagBankConnectService
{
    public function authorizationUrl(Department $department, string $state): string
    {
        $credentials = $this->applicationCredentials($department->paymentEnvironment());

        return $credentials['authorize_url'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $credentials['client_id'],
            'redirect_uri' => $this->redirectUri(),
            'scope' => 'payments.read payments.create payments.refund accounts.read',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string, mixed> */
    public function exchangeAuthorizationCode(Department $department, string $code): array
    {
        return $this->requestAndStoreTokens($department, '/oauth2/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
        ]);
    }

    public function accessToken(Department $department): ?string
    {
        $settings = $department->payment_settings ?? [];

        if (($settings['connect_status'] ?? null) !== 'connected') {
            return null;
        }

        $expiresAt = filled($settings['connect_token_expires_at'] ?? null)
            ? Carbon::parse((string) $settings['connect_token_expires_at'])
            : null;

        if ($expiresAt?->lessThanOrEqualTo(now()->addMinutes(5))) {
            $this->refreshAccessToken($department);
            $settings = $department->fresh()->payment_settings ?? [];
        }

        return $this->decrypt($settings['connect_access_token'] ?? null);
    }

    /** @return array<string, mixed> */
    public function refreshAccessToken(Department $department): array
    {
        $refreshToken = $this->decrypt(($department->payment_settings ?? [])['connect_refresh_token'] ?? null);

        if (blank($refreshToken)) {
            throw new RuntimeException('A conta PagBank precisa ser conectada novamente.');
        }

        return $this->requestAndStoreTokens($department, '/oauth2/refresh', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    public function disconnect(Department $department): void
    {
        $settings = $department->payment_settings ?? [];

        foreach ([
            'connect_status',
            'connect_access_token',
            'connect_refresh_token',
            'connect_token_expires_at',
            'connect_account_id',
            'connect_connected_at',
            'connect_refreshed_at',
            'connect_scopes',
            'validated_at',
            'last_test_status',
        ] as $key) {
            unset($settings[$key]);
        }

        $department->forceFill(['payment_settings' => $settings])->save();
    }

    public function isConfigured(string $environment): bool
    {
        try {
            $this->applicationCredentials($environment);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function redirectUri(): string
    {
        return filled(config('services.pagbank.connect_redirect_uri'))
            ? (string) config('services.pagbank.connect_redirect_uri')
            : route('settings.pagbank-connect.callback');
    }

    /** @return array<string, mixed> */
    private function requestAndStoreTokens(Department $department, string $path, array $payload): array
    {
        $environment = $department->paymentEnvironment();
        $credentials = $this->applicationCredentials($environment);
        $baseUrl = $environment === 'sandbox'
            ? (string) config('services.pagbank.sandbox_base_url')
            : (string) config('services.pagbank.base_url');

        $request = Http::acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->withHeaders([
                'X_CLIENT_ID' => $credentials['client_id'],
                'X_CLIENT_SECRET' => $credentials['client_secret'],
            ]);

        if (filled($credentials['platform_token'])) {
            $request = $request->withToken($credentials['platform_token']);
        }

        $response = $request->post(rtrim($baseUrl, '/').$path, $payload);
        $body = $response->json() ?? [];

        if (! $response->successful() || blank($body['access_token'] ?? null)) {
            $message = is_string($body['message'] ?? null) ? $body['message'] : null;
            throw new RuntimeException('O PagBank não concluiu a autorização da conta'.($message ? ': '.$message : '.'));
        }

        $settings = $department->fresh()->payment_settings ?? [];
        $settings['connect_status'] = 'connected';
        $settings['connect_access_token'] = Crypt::encryptString((string) $body['access_token']);

        if (filled($body['refresh_token'] ?? null)) {
            $settings['connect_refresh_token'] = Crypt::encryptString((string) $body['refresh_token']);
        }

        $settings['connect_token_expires_at'] = $this->resolveExpiration($body)?->toIso8601String();
        $settings['connect_account_id'] = $body['account_id'] ?? $body['accountId'] ?? ($settings['connect_account_id'] ?? null);
        $settings['connect_scopes'] = $body['scope'] ?? $body['scopes'] ?? ($settings['connect_scopes'] ?? null);
        $settings['connect_connected_at'] ??= now()->toIso8601String();
        $settings['connect_refreshed_at'] = now()->toIso8601String();

        $department->forceFill(['payment_settings' => $settings])->save();

        return $body;
    }

    /** @return array{client_id:string,client_secret:string,platform_token:string,authorize_url:string} */
    private function applicationCredentials(string $environment): array
    {
        $environment = $environment === 'sandbox' ? 'sandbox' : 'production';
        $settings = (array) config('services.pagbank.connect.'.$environment, []);
        $clientId = trim((string) ($settings['client_id'] ?? ''));
        $clientSecret = trim((string) ($settings['client_secret'] ?? ''));

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Configure o Client ID e o Client Secret do PagBank Connect para o ambiente selecionado.');
        }

        return [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'platform_token' => trim((string) ($settings['platform_token'] ?? '')),
            'authorize_url' => rtrim((string) ($settings['authorize_url'] ?? ''), '/'),
        ];
    }

    private function resolveExpiration(array $body): ?Carbon
    {
        $seconds = $body['expires_in'] ?? $body['access_token_expires_in'] ?? null;

        if (is_numeric($seconds) && (int) $seconds > 0) {
            return now()->addSeconds((int) $seconds);
        }

        $value = $body['expires_at'] ?? $body['access_token_expires_at'] ?? null;

        if (filled($value)) {
            try {
                return Carbon::parse((string) $value);
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function decrypt(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null;
        }
    }
}
