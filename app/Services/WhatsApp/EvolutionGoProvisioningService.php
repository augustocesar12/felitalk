<?php

namespace App\Services\WhatsApp;

use App\Contracts\Messaging\MessagingConnectionProvider;
use App\Data\Messaging\ConnectionChallengeDTO;
use App\Data\Messaging\ConnectionStatusDTO;
use App\Exceptions\MessagingConnectionException;
use App\Models\WhatsappInstance;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class EvolutionGoProvisioningService implements MessagingConnectionProvider
{
    public function isConfigured(): bool
    {
        return filled(config('services.evolution_go.base_url')) && filled(config('services.evolution_go.global_api_key'));
    }

    public function createConnection(string $name, string $token, ?string $correlationId = null): array
    {
        $response = $this->send('create_instance', fn () => $this->adminRequest($correlationId)->post('/instance/create', ['name' => $name, 'token' => $token]));
        $payload = $this->json($response, 'create_instance');
        $remoteId = data_get($payload, 'data.id') ?? data_get($payload, 'data.instanceId') ?? data_get($payload, 'instanceId') ?? data_get($payload, 'id');
        $remoteToken = data_get($payload, 'data.token') ?? data_get($payload, 'data.apiKey') ?? data_get($payload, 'data.apikey') ?? data_get($payload, 'token') ?? data_get($payload, 'apiKey') ?? data_get($payload, 'apikey');
        if (blank($remoteId) || blank($remoteToken)) {
            throw new MessagingConnectionException('invalid_response', 'create_instance', $response->status(), null, false, 'O provider não retornou o identificador e o token da instância.');
        }

        return ['remote_id' => (string) $remoteId, 'token' => (string) $remoteToken, 'payload' => $payload];
    }

    public function create(string $name, string $token): array
    {
        return $this->createConnection($name, $token);
    }

    public function requestPairingCode(WhatsappInstance $instance, string $phone, string $webhookUrl, ?string $correlationId = null): ConnectionChallengeDTO
    {
        $this->startOrResumeConnection($instance, $webhookUrl, $correlationId);
        $this->waitBeforeChallenge();
        $this->primeClientForPairing($instance, $correlationId);
        $payload = $this->retryChallenge(function () use ($instance, $phone, $correlationId): array {
            $response = $this->send('request_pairing_code', fn () => $this->instanceRequest($instance, $correlationId)->post('/instance/pair', ['phone' => $phone, 'subscribe' => $this->subscriptions()]));
            $payload = $this->json($response, 'request_pairing_code');
            if ($this->pairingCodeFrom($payload) === null) {
                throw new MessagingConnectionException('invalid_response', 'request_pairing_code', $response->status(), null, true, 'O provider ainda não retornou o código de pareamento.');
            }

            return $payload;
        });
        $code = $this->pairingCodeFrom($payload);

        return new ConnectionChallengeDTO('pairing_code', null, $code, $this->expiresAt(), $this->providerStatus($payload));
    }

    public function requestQrCode(WhatsappInstance $instance, string $webhookUrl, ?string $correlationId = null): ConnectionChallengeDTO
    {
        $payload = $this->startOrResumeConnection($instance, $webhookUrl, $correlationId);
        $qr = $this->qrFrom($payload);

        if ($qr !== null) {
            return new ConnectionChallengeDTO('qr', $qr, null, $this->expiresAt(), $this->providerStatus($payload));
        }

        $this->waitBeforeChallenge();

        return $this->retryChallenge(fn (): ConnectionChallengeDTO => $this->refreshQrCode($instance, $correlationId));
    }

    public function refreshQrCode(WhatsappInstance $instance, ?string $correlationId = null): ConnectionChallengeDTO
    {
        $response = $this->send('request_qr_code', fn () => $this->instanceRequest($instance, $correlationId)->get('/instance/qr'));
        $payload = $this->json($response, 'request_qr_code');
        $qr = $this->qrFrom($payload);
        if ($qr === null) {
            throw new MessagingConnectionException('invalid_response', 'request_qr_code', $response->status(), null, true, 'O provider ainda não retornou o QR Code.');
        }

        return new ConnectionChallengeDTO('qr', $qr, null, $this->expiresAt(), $this->providerStatus($payload));
    }

    public function connect(WhatsappInstance $instance, string $phone, string $webhookUrl): array
    {
        return $this->requestPairingCode($instance, $phone, $webhookUrl)->toArray();
    }

    public function connectWithQr(WhatsappInstance $instance, string $webhookUrl): array
    {
        return $this->requestQrCode($instance, $webhookUrl)->toArray();
    }

    public function getConnectionStatus(WhatsappInstance $instance, ?string $correlationId = null): ConnectionStatusDTO
    {
        $response = $this->send('connection_status', fn () => $this->instanceRequest($instance, $correlationId)->get('/instance/status'));
        $payload = $this->json($response, 'connection_status');
        $loggedIn = data_get($payload, 'data.loggedIn') ?? data_get($payload, 'data.LoggedIn')
            ?? data_get($payload, 'loggedIn') ?? data_get($payload, 'LoggedIn');
        $transportConnected = data_get($payload, 'data.connected') ?? data_get($payload, 'data.Connected')
            ?? data_get($payload, 'connected') ?? data_get($payload, 'Connected');
        $status = $this->providerStatus($payload);
        $connected = $loggedIn !== null
            ? ((bool) $loggedIn && ($transportConnected === null || (bool) $transportConnected))
            : ((bool) $transportConnected || in_array($status, ['open', 'connected', 'online'], true));
        $ready = $connected || (bool) $transportConnected;

        return new ConnectionStatusDTO($connected, $connected ? 'connected' : ($ready ? 'awaiting_pairing' : ($status ?: 'connecting')), $ready);
    }

    public function status(WhatsappInstance $instance): array
    {
        $status = $this->getConnectionStatus($instance);

        return ['connected' => $status->connected, 'status' => $status->status, 'payload' => $status->metadata];
    }

    public function connectedPhoneNumber(WhatsappInstance $instance): ?string
    {
        if (blank($instance->remote_instance_id)) {
            return null;
        }

        $response = $this->send('instance_info', fn () => $this->adminRequest(null)
            ->get('/instance/info/'.$instance->remote_instance_id));
        $jid = (string) data_get($this->json($response, 'instance_info'), 'data.jid', '');
        if (preg_match('/^([0-9]{12,15})(?::[0-9]+)?@s\.whatsapp\.net$/', $jid, $matches) !== 1) {
            return null;
        }

        $phone = PhoneNumber::normalize($matches[1]);

        return PhoneNumber::isValid($phone) ? $phone : null;
    }

    public function qrCode(WhatsappInstance $instance): array
    {
        return $this->refreshQrCode($instance)->toArray();
    }

    private function startConnection(WhatsappInstance $instance, string $webhookUrl, ?string $correlationId): array
    {
        $response = $this->send('start_connection', fn () => $this->instanceRequest($instance, $correlationId)->post('/instance/connect', [
            'webhookUrl' => $webhookUrl, 'subscribe' => $this->subscriptions(), 'immediate' => true,
        ]));

        return $this->json($response, 'start_connection');
    }

    private function startOrResumeConnection(WhatsappInstance $instance, string $webhookUrl, ?string $correlationId): array
    {
        try {
            return $this->startConnection($instance, $webhookUrl, $correlationId);
        } catch (MessagingConnectionException $exception) {
            if ($exception->category !== 'conflict') {
                throw $exception;
            }

            try {
                $status = $this->getConnectionStatus($instance, $correlationId);
                if ($status->connected) {
                    throw new MessagingConnectionException(
                        'conflict',
                        'start_connection',
                        409,
                        $exception->providerCode,
                        false,
                        'A instância já está autenticada.',
                        $exception->providerMessage,
                    );
                }

                return ['status' => $status->status];
            } catch (MessagingConnectionException $statusException) {
                if ($statusException->category === 'conflict') {
                    throw $statusException;
                }

                // Um connect idempotente pode responder conflito enquanto o
                // cliente sobe. O desafio seguinte confirma o estado real.
                return ['status' => 'connecting'];
            }
        }
    }

    private function subscriptions(): array
    {
        return ['MESSAGE', 'SEND_MESSAGE', 'CONNECTION', 'QRCODE'];
    }

    private function adminRequest(?string $correlationId): PendingRequest
    {
        return $this->baseRequest($correlationId)->withHeaders(['apikey' => (string) config('services.evolution_go.global_api_key')]);
    }

    private function instanceRequest(WhatsappInstance $instance, ?string $correlationId): PendingRequest
    {
        if (blank($instance->api_key) || blank($instance->remote_instance_id)) {
            throw new MessagingConnectionException('configuration', 'authenticate_instance', null, null, false, 'A instância não possui credenciais completas.');
        }

        return $this->baseRequest($correlationId)->withHeaders(['apikey' => (string) $instance->api_key, 'instanceId' => (string) $instance->remote_instance_id]);
    }

    private function baseRequest(?string $correlationId): PendingRequest
    {
        $request = Http::baseUrl(rtrim((string) config('services.evolution_go.base_url'), '/'))->acceptJson()->asJson()
            ->connectTimeout((int) config('services.evolution_go.connect_timeout', 10))->timeout((int) config('services.evolution_go.timeout', 30));

        return filled($correlationId) ? $request->withHeaders(['X-Correlation-ID' => $correlationId]) : $request;
    }

    private function send(string $operation, callable $callback): Response
    {
        try {
            $response = $callback();
        } catch (ConnectionException $exception) {
            throw new MessagingConnectionException('timeout', $operation, null, null, true, $exception->getMessage());
        } catch (MessagingConnectionException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new MessagingConnectionException('unavailable', $operation, null, null, true, $exception->getMessage());
        }
        if (! $response->successful()) {
            $status = $response->status();
            $body = $response->json();
            $code = is_array($body) ? data_get($body, 'code') ?? data_get($body, 'error.code') : null;
            $providerMessage = is_array($body)
                ? data_get($body, 'message') ?? data_get($body, 'error.message') ?? (is_string(data_get($body, 'error')) ? data_get($body, 'error') : null)
                : null;
            $normalizedMessage = mb_strtolower(trim((string) $providerMessage));
            $challengePending = in_array($operation, ['request_qr_code', 'request_pairing_code'], true)
                && ($status >= 500 || str_contains($normalizedMessage, 'please wait')
                    || str_contains($normalizedMessage, 'no qr code available')
                    || str_contains($normalizedMessage, 'failed to initialize client'));
            $category = match (true) {
                $challengePending => 'challenge_pending',
                in_array($status, [401, 403], true) => 'authentication', $status === 404 => 'not_found',
                $status === 409 => 'conflict', $status === 408 => 'timeout', $status === 429 => 'rate_limit',
                $status >= 500 => 'unavailable', default => 'provider_error',
            };
            throw new MessagingConnectionException(
                $category,
                $operation,
                $status,
                is_scalar($code) ? (string) $code : null,
                $challengePending || $status === 408 || $status === 429 || $status >= 500,
                'Provider HTTP '.$status.'.',
                is_string($providerMessage) ? mb_substr(trim(preg_replace('/\s+/', ' ', $providerMessage) ?? $providerMessage), 0, 300) : null,
            );
        }

        return $response;
    }

    private function json(Response $response, string $operation): array
    {
        $payload = $response->json();
        if (! is_array($payload)) {
            throw new MessagingConnectionException('invalid_response', $operation, $response->status(), null, false, 'O provider retornou JSON inválido.');
        }

        return $payload;
    }

    private function qrFrom(array $payload): ?string
    {
        $value = data_get($payload, 'data.Qrcode') ?? data_get($payload, 'data.qrcode') ?? data_get($payload, 'data.qrCode') ?? data_get($payload, 'data.base64') ?? data_get($payload, 'Qrcode') ?? data_get($payload, 'qrcode') ?? data_get($payload, 'qrCode') ?? data_get($payload, 'base64');
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        if (str_starts_with($value, 'data:image/') || filter_var($value, FILTER_VALIDATE_URL)) {
            return $value;
        }

        return 'data:image/png;base64,'.$value;
    }

    private function pairingCodeFrom(array $payload): ?string
    {
        $value = data_get($payload, 'data.PairingCode') ?? data_get($payload, 'data.pairingCode') ?? data_get($payload, 'data.code') ?? data_get($payload, 'pairingCode') ?? data_get($payload, 'PairingCode') ?? data_get($payload, 'code');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function providerStatus(array $payload): string
    {
        return strtolower(trim((string) (data_get($payload, 'data.status') ?? data_get($payload, 'status') ?? 'connecting')));
    }

    private function expiresAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->addSeconds((int) config('services.evolution_go.challenge_ttl_seconds', 300));
    }

    private function waitBeforeChallenge(): void
    {
        $milliseconds = max(0, (int) config('services.evolution_go.challenge_initial_delay_ms', 1000));
        if ($milliseconds > 0) {
            usleep($milliseconds * 1000);
        }
    }

    private function retryChallenge(callable $callback): mixed
    {
        $attempts = max(1, min(3, (int) config('services.evolution_go.challenge_retry_attempts', 2)));
        $delay = max(0, (int) config('services.evolution_go.challenge_retry_delay_ms', 1000));
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $callback();
            } catch (MessagingConnectionException $exception) {
                if (! $exception->retryable || $attempt === $attempts) {
                    if ($exception->category === 'challenge_pending' && $attempt === $attempts) {
                        throw new MessagingConnectionException(
                            'provider_initialization_failed',
                            $exception->operation,
                            $exception->httpStatus,
                            $exception->providerCode,
                            false,
                            $exception->getMessage(),
                            $exception->providerMessage,
                        );
                    }
                    throw $exception;
                }
                if ($delay > 0) {
                    usleep($delay * $attempt * 1000);
                }
            }
        }

        throw new MessagingConnectionException('challenge_pending', 'challenge', null, null, true);
    }

    private function primeClientForPairing(WhatsappInstance $instance, ?string $correlationId): void
    {
        try {
            $status = $this->getConnectionStatus($instance, $correlationId);
            if ($status->connected) {
                throw new MessagingConnectionException('conflict', 'request_pairing_code', 409, null, false, 'A instância já está autenticada.');
            }
        } catch (MessagingConnectionException $exception) {
            if (in_array($exception->category, ['authentication', 'not_found', 'conflict'], true)) {
                throw $exception;
            }
            // Versões antigas podem falhar no status enquanto criam o cliente.
            // O endpoint de pairing continuará sendo a fonte do resultado final.
        }
    }
}
