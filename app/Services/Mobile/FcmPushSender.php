<?php

namespace App\Services\Mobile;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class FcmPushSender
{
    public function send(string $token, string $eventKey): string
    {
        $path = config('mobile.fcm_service_account_path');
        if (! is_string($path) || ! is_readable($path)) {
            throw new RuntimeException('FCM credentials unavailable.');
        }
        $credentials = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $project = $credentials['project_id'] ?? '';
        if (! preg_match('/^[a-z0-9-]+$/D', $project)) {
            throw new RuntimeException('Invalid FCM project.');
        }
        $access = Cache::remember('fcm:access:'.hash('sha256', $project.($credentials['client_email'] ?? '')), 3000,
            fn () => $this->accessToken($credentials));
        $response = Http::withToken($access)->acceptJson()->connectTimeout(5)->timeout(15)
            ->withoutRedirecting()->post('https://fcm.googleapis.com/v1/projects/'.$project.'/messages:send', [
                'message' => [
                    'token' => $token,
                    'notification' => ['title' => 'Novo agendamento', 'body' => 'Abra o FeliTalk Serviços para consultar a agenda.'],
                    'android' => ['priority' => 'high', 'ttl' => '900s', 'notification' => [
                        'channel_id' => 'scheduling', 'tag' => $eventKey,
                    ]],
                    'data' => ['type' => 'guided_booking', 'event_key' => $eventKey],
                ],
            ]);
        if ($response->successful()) {
            return 'accepted';
        }
        if (collect($response->json('error.details', []))->contains(fn ($detail) => ($detail['errorCode'] ?? null) === 'UNREGISTERED')) {
            return 'unregistered';
        }
        // Do not blindly repeat a potentially accepted provider request.
        return 'failed';
    }

    private function accessToken(array $credentials): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = now()->timestamp;
        $jwt = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)).'.'
            .$encode(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now, 'exp' => $now + 3600,
            ], JSON_THROW_ON_ERROR));
        if (! openssl_sign($jwt, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('FCM authorization unavailable.');
        }
        $response = Http::asForm()->connectTimeout(5)->timeout(15)->withoutRedirecting()
            ->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt.'.'.$encode($signature),
            ]);
        $access = $response->json('access_token');
        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new RuntimeException('FCM authorization unavailable.');
        }

        return $access;
    }
}
