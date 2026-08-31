<?php

namespace App\Services\Payments;

use App\Models\Department;
use App\Models\Organization;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PagBankConnectService
{
    private const AUTHORIZATION_SCOPE = 'payments.read payments.create accounts.read';

    public function authorizationUrl(Department $department, string $state): string
    {
        $credentials = $this->applicationCredentials($department);

        $url = $credentials['authorize_url'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $credentials['client_id'],
            'redirect_uri' => $this->redirectUri(),
            'scope' => self::AUTHORIZATION_SCOPE,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);

        $artifact = $this->storeHomologationArtifacts(
            $department,
            'authorization-redirect',
            'GET',
            $url,
            [],
            [],
            null,
            []
        );
        $this->rememberDepartmentArtifact($department, 'authorization_redirect', $artifact);

        return $url;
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

    public function isConfigured(Department $department): bool
    {
        try {
            $this->applicationCredentials($department);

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
    public function applicationSummary(Department $department): array
    {
        $environment = $department->paymentEnvironment();
        $stored = $this->storedApplication($department->organization, $environment);

        return [
            'configured' => $this->isConfigured($department),
            'environment' => $environment,
            'client_id' => $stored['client_id'] ?? config('services.pagbank.connect.'.$environment.'.client_id'),
            'account_id' => $stored['account_id'] ?? null,
            'name' => $stored['name'] ?? null,
            'created_at' => $stored['created_at'] ?? null,
            'redirect_uri' => $this->redirectUri(),
            'source' => $stored !== [] ? 'database' : 'environment',
            'homologation_artifacts' => $this->artifactAvailability($department),
        ];
    }

    public function homologationArtifactPath(Department $department, string $artifact): ?string
    {
        $application = $this->storedApplication($department->organization, $department->paymentEnvironment());
        $applicationHomologation = is_array($application['local_homologation'] ?? null)
            ? $application['local_homologation']
            : [];
        $connectHomologation = is_array(($department->payment_settings ?? [])['connect_homologation'] ?? null)
            ? ($department->payment_settings ?? [])['connect_homologation']
            : [];

        $path = match ($artifact) {
            'application-request' => $applicationHomologation['request_path'] ?? null,
            'application-response' => $applicationHomologation['response_path'] ?? null,
            'authorization-redirect' => $connectHomologation['authorization_redirect']['request_path'] ?? null,
            'token-request' => $connectHomologation['authorization_code']['request_path'] ?? null,
            'token-response' => $connectHomologation['authorization_code']['response_path'] ?? null,
            'refresh-request' => $connectHomologation['refresh']['request_path'] ?? null,
            'refresh-response' => $connectHomologation['refresh']['response_path'] ?? null,
            default => null,
        };

        return is_string($path) && str_starts_with($path, 'pagbank-homologation/connect/')
            ? $path
            : null;
    }

    /** @return array<string, mixed> */
    public function createApplicationFromToken(Department $department, string $platformToken, array $overrides = []): array
    {
        $organization = $department->organization()->firstOrFail();
        $applicationUrl = rtrim((string) config('app.url'), '/');
        $organizationWebsite = trim((string) ($organization->settings['website'] ?? ''));

        return $this->createApplication($department, [
            'name' => trim((string) ($overrides['name'] ?? '')) ?: (string) config('app.name'),
            'description' => trim((string) ($overrides['description'] ?? '')) ?: 'Plataforma SaaS de atendimento e venda de ingressos e mesas',
            'site' => trim((string) ($overrides['site'] ?? '')) ?: ($organizationWebsite !== '' ? $organizationWebsite : $applicationUrl),
            'logo' => trim((string) ($overrides['logo'] ?? '')) ?: $applicationUrl.'/images/pagbank-connect-logo.svg',
            'platform_token' => $platformToken,
        ]);
    }

    /** @return array<string, mixed> */
    public function createApplication(Department $department, array $data): array
    {
        $environment = $department->paymentEnvironment();
        $baseUrl = $environment === 'sandbox'
            ? (string) config('services.pagbank.sandbox_base_url')
            : (string) config('services.pagbank.base_url');
        $platformToken = trim((string) ($data['platform_token'] ?? ''));
        $payload = [
            'name' => trim((string) $data['name']),
            'description' => trim((string) ($data['description'] ?? '')),
            'site' => trim((string) $data['site']),
            'redirect_uri' => $this->redirectUri(),
            'logo' => trim((string) $data['logo']),
        ];
        $endpoint = rtrim($baseUrl, '/').'/oauth2/application';

        $response = Http::withToken($platformToken)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->post($endpoint, $payload);
        $body = $response->json() ?? [];
        $artifact = $this->storeHomologationArtifacts(
            $department,
            'application',
            'POST',
            $endpoint,
            ['Authorization' => 'Bearer '.$platformToken, 'Content-Type' => 'application/json'],
            $payload,
            $response->status(),
            $body
        );
        $clientId = $body['client_id'] ?? $body['clientId'] ?? null;
        $clientSecret = $body['client_secret'] ?? $body['clientSecret'] ?? null;

        if (! $response->successful() || blank($clientId) || blank($clientSecret)) {
            $message = is_string($body['message'] ?? null) ? $body['message'] : null;
            throw new RuntimeException(
                'O PagBank não retornou Client ID e Client Secret para a aplicação'.($message ? ': '.$message : '.')
            );
        }

        $organization = $department->organization()->firstOrFail();
        $settings = $organization->settings ?? [];
        $settings['payment_providers']['pagbank']['applications'][$environment] = [
            'client_id' => (string) $clientId,
            'client_secret' => Crypt::encryptString((string) $clientSecret),
            'platform_token' => Crypt::encryptString($platformToken),
            'account_id' => $body['account_id'] ?? $body['accountId'] ?? null,
            'name' => $payload['name'],
            'site' => $payload['site'],
            'logo' => $payload['logo'],
            'redirect_uri' => $payload['redirect_uri'],
            'created_at' => now()->toIso8601String(),
            'local_homologation' => $artifact,
        ];
        $organization->forceFill(['settings' => $settings])->save();

        return $body;
    }

    /** @return array<string, mixed> */
    private function requestAndStoreTokens(Department $department, string $path, array $payload): array
    {
        $environment = $department->paymentEnvironment();
        $credentials = $this->applicationCredentials($department);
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
        $operation = $path === '/oauth2/refresh' ? 'refresh' : 'authorization-code';
        $artifact = $this->storeHomologationArtifacts(
            $department,
            $operation,
            'POST',
            rtrim($baseUrl, '/').$path,
            [
                'X_CLIENT_ID' => $credentials['client_id'],
                'X_CLIENT_SECRET' => $credentials['client_secret'],
                'Authorization' => filled($credentials['platform_token']) ? 'Bearer '.$credentials['platform_token'] : null,
                'Content-Type' => 'application/json',
            ],
            $payload,
            $response->status(),
            $body
        );
        $artifactKey = $path === '/oauth2/refresh' ? 'refresh' : 'authorization_code';
        $this->rememberDepartmentArtifact($department, $artifactKey, $artifact);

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

    /** @return array<string, bool> */
    private function artifactAvailability(Department $department): array
    {
        return collect([
            'application-request',
            'application-response',
            'authorization-redirect',
            'token-request',
            'token-response',
            'refresh-request',
            'refresh-response',
        ])->mapWithKeys(function (string $artifact) use ($department) {
            $path = $this->homologationArtifactPath($department, $artifact);

            return [$artifact => $path !== null && Storage::disk('local')->exists($path)];
        })->all();
    }

    /** @param array<string, mixed> $artifact */
    private function rememberDepartmentArtifact(Department $department, string $key, array $artifact): void
    {
        if ($artifact === []) {
            return;
        }

        $settings = $department->fresh()->payment_settings ?? [];
        $homologation = is_array($settings['connect_homologation'] ?? null)
            ? $settings['connect_homologation']
            : ['disk' => 'local'];
        $homologation['disk'] = 'local';
        $homologation[$key] = $artifact;
        $settings['connect_homologation'] = $homologation;
        $department->forceFill(['payment_settings' => $settings])->save();
    }

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $requestBody
     * @param  array<string, mixed>  $responseBody
     * @return array<string, mixed>
     */
    private function storeHomologationArtifacts(
        Department $department,
        string $operation,
        string $method,
        string $url,
        array $headers,
        array $requestBody,
        ?int $responseStatus,
        array $responseBody
    ): array {
        try {
            $capturedAt = now();
            $directory = sprintf(
                'pagbank-homologation/connect/org-%d/department-%d/%s/%s-%s',
                $department->organization_id,
                $department->id,
                $capturedAt->format('Y/m/d'),
                Str::slug($operation),
                Str::lower(Str::random(8))
            );
            $requestPath = $directory.'/request.json';
            $responsePath = $responseStatus !== null ? $directory.'/response.json' : null;
            $options = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $requestDocument = [
                'captured_at' => $capturedAt->toISOString(),
                'operation' => $operation,
                'direction' => 'sistema -> PagBank',
                'method' => strtoupper($method),
                'url' => $this->sanitizeUrl($url),
                'headers' => $this->sanitizeHomologationValue($headers),
                'body' => $this->sanitizeHomologationValue($requestBody),
            ];

            if (! Storage::disk('local')->put($requestPath, (string) json_encode($requestDocument, $options))) {
                throw new RuntimeException('O disco local recusou a gravação do request Connect.');
            }

            if ($responsePath !== null) {
                $responseDocument = [
                    'captured_at' => $capturedAt->toISOString(),
                    'operation' => $operation,
                    'direction' => 'PagBank -> sistema',
                    'http_status' => $responseStatus,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => $this->sanitizeHomologationValue($responseBody),
                ];

                if (! Storage::disk('local')->put($responsePath, (string) json_encode($responseDocument, $options))) {
                    throw new RuntimeException('O disco local recusou a gravação do response Connect.');
                }
            }

            return array_filter([
                'disk' => 'local',
                'operation' => $operation,
                'request_path' => $requestPath,
                'response_path' => $responsePath,
                'captured_at' => $capturedAt->toISOString(),
                'http_status' => $responseStatus,
            ], fn ($value) => $value !== null);
        } catch (Throwable $exception) {
            Log::warning('PagBank Connect homologation artifacts could not be stored.', [
                'department_id' => $department->id,
                'operation' => $operation,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }
    }

    private function sanitizeHomologationValue(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null) {
            $normalized = Str::lower(str_replace('-', '_', $key));
            $sensitive = $normalized === 'authorization'
                || $normalized === 'code'
                || $normalized === 'state'
                || str_contains($normalized, 'secret')
                || str_contains($normalized, 'token');

            if ($sensitive) {
                return '[REMOVIDO]';
            }
        }

        if (is_array($value)) {
            return collect($value)
                ->mapWithKeys(fn ($item, $itemKey) => [
                    $itemKey => $this->sanitizeHomologationValue($item, is_string($itemKey) ? $itemKey : null),
                ])
                ->all();
        }

        return $value;
    }

    private function sanitizeUrl(string $url): string
    {
        return (string) preg_replace_callback(
            '/([?&](?:code|state|secret|access_token|refresh_token)=)[^&]*/i',
            fn (array $matches) => $matches[1].'[REMOVIDO]',
            $url
        );
    }

    /** @return array{client_id:string,client_secret:string,platform_token:string,authorize_url:string} */
    private function applicationCredentials(Department $department): array
    {
        $environment = $department->paymentEnvironment();
        $environment = $environment === 'sandbox' ? 'sandbox' : 'production';
        $configured = (array) config('services.pagbank.connect.'.$environment, []);
        $stored = $this->storedApplication($department->organization, $environment);
        $clientId = trim((string) ($stored['client_id'] ?? $configured['client_id'] ?? ''));
        $clientSecret = $this->decrypt($stored['client_secret'] ?? null)
            ?? trim((string) ($configured['client_secret'] ?? ''));
        $platformToken = $this->decrypt($stored['platform_token'] ?? null)
            ?? trim((string) ($configured['platform_token'] ?? ''));

        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Configure o Client ID e o Client Secret do PagBank Connect para o ambiente selecionado.');
        }

        return [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'platform_token' => $platformToken,
            'authorize_url' => rtrim((string) ($configured['authorize_url'] ?? ''), '/'),
        ];
    }

    /** @return array<string, mixed> */
    private function storedApplication(?Organization $organization, string $environment): array
    {
        if (! $organization) {
            return [];
        }

        $application = $organization->settings['payment_providers']['pagbank']['applications'][$environment] ?? [];

        return is_array($application) ? $application : [];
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
