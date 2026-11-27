<?php

namespace App\Services\Scheduling;

use App\Models\Organization;
use App\Models\PlatformRegistration;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class ErproSchedulingClient
{
    public function get(Organization $organization, User $user, string $path, array $query = []): array
    {
        return $this->send($organization, $user, 'get', $path, $query);
    }

    public function post(Organization $organization, User $user, string $path, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->send($organization, $user, 'post', $path, $payload, $idempotencyKey);
    }

    public function patch(Organization $organization, User $user, string $path, array $payload): array
    {
        return $this->send($organization, $user, 'patch', $path, $payload);
    }

    public function put(Organization $organization, User $user, string $path, array $payload): array
    {
        return $this->send($organization, $user, 'put', $path, $payload);
    }

    public function delete(Organization $organization, User $user, string $path, array $payload = []): array
    {
        return $this->send($organization, $user, 'delete', $path, $payload);
    }

    public function getForAutomation(Organization $organization, string $path, array $query = []): array
    {
        return $this->send($organization, null, 'get', $path, $query);
    }

    public function postForAutomation(Organization $organization, string $path, array $payload, string $idempotencyKey): array
    {
        return $this->send($organization, null, 'post', $path, $payload, $idempotencyKey);
    }

    public function redeemMobileTicket(Organization $organization, string $ticket): array
    {
        return $this->send($organization, null, 'post', 'mobile/exchange', ['ticket' => $ticket]);
    }

    public function patchForAutomation(Organization $organization, string $path, array $payload, ?string $idempotencyKey = null): array
    {
        return $this->send($organization, null, 'patch', $path, $payload, $idempotencyKey);
    }

    private function send(Organization $organization, ?User $user, string $method, string $path, array $data, ?string $idempotencyKey = null): array
    {
        $base = rtrim((string) config('scheduling.base_url'), '/');
        if (! str_starts_with($base, 'https://') && ! (app()->environment('local', 'testing') && str_starts_with($base, 'http://'))) {
            throw new SchedulingIntegrationException('integration_not_configured', 'A integração com o ERPRO ainda não foi configurada.');
        }
        [$clientId, $secret] = $this->credentials();
        $requestId = (string) Str::uuid();
        $timestamp = (string) now()->timestamp;
        $signature = hash_hmac('sha256', implode("\n", [
            $clientId,
            (string) $organization->licensing_external_id,
            $requestId,
            $timestamp,
        ]), $secret);
        $headers = [
            'X-ERPRO-CLIENT-ID' => $clientId,
            'X-ERPRO-CLIENT-SECRET' => $secret,
            'X-ERPRO-TENANT-ID' => (string) $organization->licensing_external_id,
            'X-Request-ID' => $requestId,
            'X-Correlation-ID' => $requestId,
            'X-ERPRO-TIMESTAMP' => $timestamp,
            'X-ERPRO-SIGNATURE' => $signature,
            ...($user ? ['X-FeliTalk-User-ID' => (string) $user->id] : []),
        ];
        if ($idempotencyKey) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        try {
            $pending = Http::connectTimeout((int) config('scheduling.connect_timeout', 3))
                ->timeout((int) config('scheduling.timeout', 8))->withoutRedirecting()->acceptJson()->withHeaders($headers);
            $url = $base.'/api/integrations/felitalk/v1/scheduling/'.ltrim($path, '/');
            $response = match ($method) {
                'get' => $pending->get($url, $data),
                'patch' => $pending->patch($url, $data),
                'put' => $pending->put($url, $data),
                'delete' => $pending->delete($url, $data),
                default => $pending->post($url, $data),
            };
        } catch (ConnectionException $exception) {
            Log::warning('scheduling.erpro_unavailable', ['organization_id' => $organization->id, 'request_id' => $requestId]);
            throw new SchedulingIntegrationException('erpro_unavailable', 'O ERPRO está indisponível no momento. Tente novamente em instantes.', 503);
        }

        return $this->decode($response, $organization, $requestId);
    }

    private function decode(Response $response, Organization $organization, string $requestId): array
    {
        $json = $response->json();
        if ($response->successful() && is_array($json)) {
            return $json;
        }
        $code = (string) data_get($json, 'error.code', match ($response->status()) {
            409 => 'slot_conflict', 403 => 'forbidden', 422 => 'validation_error', default => 'erpro_error'
        });
        $message = match ($response->status()) {
            409 => filled(data_get($json, 'message'))
                ? (string) data_get($json, 'message')
                : 'Esse horário acabou de ficar indisponível. Atualizamos os horários para você escolher outro.',
            403 => 'Agenda Integrada não está disponível para esta organização ou usuário.',
            404 => 'O registro solicitado não foi encontrado no ERPRO.',
            422 => 'Revise os dados informados e tente novamente.',
            default => 'Não foi possível consultar o ERPRO agora. Tente novamente em instantes.',
        };
        Log::warning('scheduling.erpro_request_failed', ['organization_id' => $organization->id, 'request_id' => $requestId, 'status' => $response->status(), 'code' => $code]);
        throw new SchedulingIntegrationException($code, $message, $response->status());
    }

    private function credentials(): array
    {
        $registration = PlatformRegistration::query()->where('app_slug', config('event_engine.erpro_app_slug', 'felitalk'))
            ->where('registration_status', 'registered')->first();
        $clientId = (string) ($registration?->client_id ?: config('event_engine.erpro_saas_client_id'));
        $secret = (string) ($registration?->client_secret ?: config('event_engine.erpro_saas_client_secret'));
        if ($clientId === '' || $secret === '') {
            throw new SchedulingIntegrationException('integration_not_configured', 'A integração com o ERPRO ainda não foi configurada.');
        }

        return [$clientId, $secret];
    }
}
