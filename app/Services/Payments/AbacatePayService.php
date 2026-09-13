<?php

namespace App\Services\Payments;

use App\Models\Conversation;
use App\Models\ConversationPayment;
use App\Models\Department;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AbacatePayService
{
    private const HMAC_PUBLIC_KEY = 't9dXRhHHo3yDEj5pVDYz0frf7q6bMKyMRmxxCPIPp3RCplBfXRxqlC6ZpiWmOqj4L63qEaeUOtrCI8P0VMUgo6iIga2ri9ogaHFs0WIIywSMg0q7RmBfybe1E5XJcfC4IW3alNqym0tXoAKkzvfEjZxV6bE0oG2zJrNNYmUCKZyV0KZ3JS8Votf9EAWWYdiDkMkpbMdPggfh1EqHlVkMiTady6jOR3hyzGEHrIz2Ret0xHKMbiqkr9HS1JhNHDX9';

    public function createPixCharge(
        Department $department,
        Conversation $conversation,
        array $payer,
        int $amount,
        string $description,
        string $externalReference,
        array $cartItems = []
    ): array {
        $settings = $this->settings($department);
        $endpoint = rtrim($settings['base_url'], '/').'/transparents/create';
        try {
            $response = Http::withToken($settings['api_key'])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->post($endpoint, [
                    'method' => 'PIX',
                    'data' => [
                        'amount' => $amount,
                        'description' => $description,
                        'expiresIn' => $settings['expires_in'],
                        'customer' => [
                            'name' => $payer['name'],
                            'email' => $payer['email'],
                            'taxId' => $payer['tax_id'],
                            'cellphone' => $payer['cellphone'],
                        ],
                        'metadata' => [
                            'conversationId' => $conversation->id,
                            'departmentId' => $department->id,
                            'organizationId' => $conversation->organization_id,
                            'externalReference' => $externalReference,
                        ],
                    ],
                ]);
        } catch (Throwable $exception) {
            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca PIX no provider.',
                null,
                null,
                $endpoint,
                null,
            );
        }

        $body = $response->json() ?? ['raw' => $response->body()];

        if (! $response->successful() || empty($body['data']['id'])) {
            Log::warning('AbacatePay PIX charge creation failed.', [
                'department_id' => $department->id,
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'provider' => $department->payment_provider,
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'amount' => $amount,
                'description' => $description,
                'payer_email' => $payer['email'] ?? null,
                'payer_tax_id' => $payer['tax_id'] ?? null,
                'response' => $body,
            ]);

            $providerMessage = $this->extractProviderErrorMessage($body);

            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca PIX no provider.'
                .($providerMessage ? ' '.$providerMessage : ''),
                $response->status(),
                $body,
                $endpoint,
                $providerMessage,
            );
        }

        return $body;
    }

    public function testConnection(Department $department): array
    {
        $settings = $this->settings($department);
        $endpoint = rtrim($settings['base_url'], '/').'/webhooks/list';

        try {
            $response = Http::withToken($settings['api_key'])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->get($endpoint);

            $body = $response->json() ?? $response->body();

            if ($response->failed()) {
                Log::warning('AbacatePay payment provider test failed response.', [
                    'department_id' => $department->id,
                    'organization_id' => $department->organization_id,
                    'provider' => $department->payment_provider,
                    'status' => $response->status(),
                    'endpoint' => $endpoint,
                    'raw_response' => $body,
                ]);
            }

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'body' => $body,
                'endpoint' => $endpoint,
                'message' => $response->successful()
                    ? 'Conexao validada com sucesso.'
                    : $this->summarizeFailedTestResponse($response->status(), $body),
            ];
        } catch (Throwable $exception) {
            Log::warning('AbacatePay payment provider test failed.', [
                'department_id' => $department->id,
                'organization_id' => $department->organization_id,
                'provider' => $department->payment_provider,
                'endpoint' => $endpoint,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => null,
                'body' => null,
                'endpoint' => $endpoint,
                'message' => $this->summarizeFailedTestException($exception),
            ];
        }
    }

    private function summarizeFailedTestResponse(int $status, mixed $body): string
    {
        $providerMessage = $this->extractProviderErrorMessage($body);

        return match ($status) {
            401, 403 => 'API key invalida, sem permissao ou bloqueada no provider (HTTP '.$status.').'
                .($providerMessage ? ' '.$providerMessage : ''),
            404 => 'Endpoint de teste nao encontrado. Revise a Base URL configurada (HTTP 404).'
                .($providerMessage ? ' '.$providerMessage : ''),
            422 => 'Provider recusou a validacao por dados invalidos (HTTP 422).'
                .($providerMessage ? ' '.$providerMessage : ''),
            429 => 'Provider recusou o teste por limite de requisicoes (HTTP 429). Tente novamente em instantes.'
                .($providerMessage ? ' '.$providerMessage : ''),
            default => 'Provider respondeu com falha ao validar a comunicacao (HTTP '.$status.').'
                .($providerMessage ? ' '.$providerMessage : ''),
        };
    }

    private function summarizeFailedTestException(Throwable $exception): string
    {
        $message = $exception->getMessage();

        if (str_contains(Str::lower($message), 'timed out')) {
            return 'Tempo limite excedido ao tentar validar a comunicacao com o provider.';
        }

        return 'Nao foi possivel validar a comunicacao com o provider agora. Verifique rede, firewall, DNS e a Base URL configurada.';
    }

    public function extractProviderErrorMessage(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        $candidates = [
            $body['message'] ?? null,
            $body['error']['message'] ?? null,
            $body['error']['description'] ?? null,
            $body['errors'][0]['message'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return 'Detalhe do provider: '.trim($candidate);
            }
        }

        return null;
    }

    public function verifyWebhookSignature(string $rawBody, string $signature): bool
    {
        $signature = preg_replace('/^sha256=/i', '', trim($signature)) ?? trim($signature);

        if ($signature === '') {
            return false;
        }

        $binaryHmac = hash_hmac('sha256', $rawBody, self::HMAC_PUBLIC_KEY, true);
        $expectedBase64 = base64_encode($binaryHmac);
        $expectedHex = bin2hex($binaryHmac);

        return hash_equals($expectedBase64, $signature)
            || hash_equals($expectedHex, strtolower($signature));
    }

    public function settings(Department $department): array
    {
        $settings = $department->payment_settings ?? [];
        $credentials = $department->payment_credentials ?? [];

        return [
            'base_url' => rtrim((string) ($settings['base_url'] ?? config('services.abacatepay.base_url', 'https://api.abacatepay.com/v2')), '/'),
            'api_key' => trim((string) ($credentials['api_key'] ?? $settings['api_key'] ?? '')),
            'webhook_secret' => trim((string) ($credentials['webhook_secret'] ?? $settings['webhook_secret'] ?? '')),
            'environment' => ($settings['environment'] ?? 'production') === 'sandbox' ? 'sandbox' : 'production',
            'expires_in' => max(300, (int) ($settings['expires_in'] ?? 3600)),
            'default_amount' => max(0, (int) ($settings['default_amount'] ?? 0)),
            'default_description' => trim((string) ($settings['default_description'] ?? '')),
        ];
    }

    public function storeQrCodePng(ConversationPayment $payment, string $base64Image): array
    {
        $binary = $this->decodeBase64Image($base64Image);
        $relativePath = sprintf(
            'payment-qrcodes/org-%d/conversation-%d/payment-%d/qr-code.png',
            $payment->organization_id,
            $payment->conversation_id,
            $payment->id
        );

        Storage::disk('local')->put($relativePath, $binary);

        return [
            'storage_disk' => 'local',
            'storage_path' => $relativePath,
        ];
    }

    public function decodeBase64Image(string $base64Image): string
    {
        $payload = $base64Image;

        if (str_contains($payload, ',')) {
            [, $payload] = explode(',', $payload, 2);
        }

        $binary = base64_decode($payload, true);

        if (! is_string($binary) || $binary === '') {
            throw new RuntimeException('QR Code retornado pelo provider esta invalido.');
        }

        return $binary;
    }
}
