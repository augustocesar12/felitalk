<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappInstance;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class EvolutionGoProvisioningService
{
    public function isConfigured(): bool
    {
        return filled(config('services.evolution_go.base_url'))
            && filled(config('services.evolution_go.global_api_key'));
    }

    /** @return array<string, mixed> */
    public function create(string $name, string $token): array
    {
        $response = $this->adminRequest()->post('/instance/create', [
            'name' => $name,
            'token' => $token,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failureMessage(
                    'criar a instancia',
                    $response->status(),
                    $response->json() ?? $response->body()
                )
            );
        }

        $payload = $response->json() ?? [];

        $remoteId = data_get($payload, 'data.id')
            ?? data_get($payload, 'data.instanceId')
            ?? data_get($payload, 'instanceId')
            ?? data_get($payload, 'id');

        $remoteToken = data_get($payload, 'data.token')
            ?? data_get($payload, 'data.apiKey')
            ?? data_get($payload, 'data.apikey')
            ?? data_get($payload, 'token')
            ?? data_get($payload, 'apiKey')
            ?? data_get($payload, 'apikey');

        if (blank($remoteId)) {
            throw new RuntimeException(
                'A Evolution Go criou a instancia, mas nao retornou seu identificador. Confira a versao no Swagger do servidor.'
            );
        }

        if (blank($remoteToken)) {
            throw new RuntimeException(
                'A Evolution Go criou a instancia, mas nao retornou o token da instancia.'
            );
        }

        return [
            'remote_id' => (string) $remoteId,
            'token' => (string) $remoteToken,
            'payload' => $payload,
        ];
    }

    /** @return array<string, mixed> */
    public function connect(
        WhatsappInstance $instance,
        string $phone,
        string $webhookUrl
    ): array {
        $this->startConnection($instance, $webhookUrl);

        $pairResponse = $this->instanceRequest($instance)
            ->post('/instance/pair', [
                'phone' => $phone,
                'subscribe' => $this->subscriptions(),
            ]);

        if (! $pairResponse->successful()) {
            throw new RuntimeException(
                $this->failureMessage(
                    'gerar o codigo de pareamento',
                    $pairResponse->status(),
                    $pairResponse->json() ?? $pairResponse->body()
                )
            );
        }

        return $this->sanitizePairingCodePayload(
            $pairResponse->json() ?? []
        );
    }

    /** @return array<string, mixed> */
    public function connectWithQr(
        WhatsappInstance $instance,
        string $webhookUrl
    ): array {
        $this->startConnection($instance, $webhookUrl);

        return $this->qrCode($instance);
    }

    private function startConnection(
        WhatsappInstance $instance,
        string $webhookUrl
    ): void {
        $response = $this->instanceRequest($instance)->post('/instance/connect', [
            'webhookUrl' => $webhookUrl,
            'subscribe' => $this->subscriptions(),
            'immediate' => true,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failureMessage(
                    'iniciar o pareamento',
                    $response->status(),
                    $response->json() ?? $response->body()
                )
            );
        }

    }

    /** @return list<string> */
    private function subscriptions(): array
    {
        return ['MESSAGE', 'SEND_MESSAGE', 'CONNECTION', 'QRCODE'];
    }

    /** @return array<string, mixed> */
    public function status(WhatsappInstance $instance): array
    {
        $response = $this->instanceRequest($instance)
            ->get('/instance/status');

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failureMessage(
                    'consultar o status',
                    $response->status(),
                    $response->json() ?? $response->body()
                )
            );
        }

        $payload = $response->json() ?? [];

        $connected = (bool) (
            data_get($payload, 'data.loggedIn')
            ?? data_get($payload, 'data.LoggedIn')
            ?? data_get($payload, 'data.connected')
            ?? data_get($payload, 'data.Connected')
            ?? data_get($payload, 'loggedIn')
            ?? data_get($payload, 'LoggedIn')
            ?? data_get($payload, 'connected')
            ?? data_get($payload, 'Connected')
            ?? false
        );

        $status = strtolower(
            (string) (
                data_get($payload, 'data.status')
                ?? data_get($payload, 'status')
                ?? ''
            )
        );

        return [
            'connected' => $connected
                || in_array(
                    $status,
                    ['open', 'connected', 'online'],
                    true
                ),
            'payload' => $payload,
        ];
    }

    /** @return array<string, mixed> */
    public function qrCode(WhatsappInstance $instance): array
    {
        $response = $this->instanceRequest($instance)
            ->get('/instance/qr');

        if (! $response->successful()) {
            return [];
        }

        return $this->sanitizeQrPayload(
            $response->json() ?? []
        );
    }

    private function adminRequest(): PendingRequest
    {
        return $this->baseRequest()->withHeaders([
            'apikey' => (string) config(
                'services.evolution_go.global_api_key'
            ),
        ]);
    }

    private function instanceRequest(
        WhatsappInstance $instance
    ): PendingRequest {
        if (blank($instance->api_key)) {
            throw new RuntimeException(
                'A instancia do WhatsApp nao possui token de autenticacao.'
            );
        }

        if (blank($instance->remote_instance_id)) {
            throw new RuntimeException(
                'A instancia do WhatsApp nao possui identificador remoto.'
            );
        }

        return $this->baseRequest()->withHeaders([
            'apikey' => (string) $instance->api_key,
            'instanceId' => (string) $instance->remote_instance_id,
        ]);
    }

    private function baseRequest(): PendingRequest
    {
        return Http::baseUrl(
            rtrim(
                (string) config('services.evolution_go.base_url'),
                '/'
            )
        )
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(
                (int) config('services.evolution_go.timeout', 30)
            );
    }

    /** @return array<string, mixed> */
    private function sanitizeQrPayload(array $payload): array
    {
        $qrCode = data_get($payload, 'data.Qrcode')
            ?? data_get($payload, 'data.qrcode')
            ?? data_get($payload, 'data.qrCode')
            ?? data_get($payload, 'Qrcode')
            ?? data_get($payload, 'qrcode')
            ?? data_get($payload, 'qrCode');

        if (! is_string($qrCode) || trim($qrCode) === '') {
            return [];
        }

        if (! str_starts_with($qrCode, 'data:image/')) {
            $qrCode = 'data:image/png;base64,'.$qrCode;
        }

        return ['qr_code' => $qrCode];
    }

    /** @return array<string, mixed> */
    private function sanitizePairingCodePayload(array $payload): array
    {
        $pairingCode = data_get($payload, 'data.PairingCode')
            ?? data_get($payload, 'data.pairingCode')
            ?? data_get($payload, 'data.code')
            ?? data_get($payload, 'pairingCode')
            ?? data_get($payload, 'PairingCode')
            ?? data_get($payload, 'code');

        if (! is_string($pairingCode) || trim($pairingCode) === '') {
            return [];
        }

        return ['pairing_code' => $pairingCode];
    }

    private function failureMessage(
        string $action,
        int $status,
        mixed $body
    ): string {
        $providerMessage = is_array($body)
            ? (
                data_get($body, 'message')
                ?? data_get($body, 'error')
                ?? data_get($body, 'response.message')
            )
            : null;

        return 'Nao foi possivel '
            .$action
            .' na Evolution Go (HTTP '
            .$status
            .').'
            .(
                is_string($providerMessage)
                && $providerMessage !== ''
                    ? ' '.$providerMessage
                    : ''
            );
    }
}
