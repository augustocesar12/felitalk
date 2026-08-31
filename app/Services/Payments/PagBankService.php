<?php

namespace App\Services\Payments;

use App\Models\Conversation;
use App\Models\ConversationPayment;
use App\Models\Department;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PagBankService
{
    public function __construct(private readonly PagBankConnectService $connectService) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $requestHeaders
     * @param  array<string, mixed>  $responseBody
     * @return array<string, string>|null
     */
    public function storeWebhookHomologationArtifacts(
        ConversationPayment $payment,
        string $method,
        string $url,
        array $requestHeaders,
        array $payload,
        int $responseStatus,
        array $responseBody,
        string $receivedStatus
    ): ?array {
        try {
            $capturedAt = now();
            $status = Str::slug(Str::lower($receivedStatus)) ?: 'sem-status';
            $directory = sprintf(
                'pagbank-homologation/org-%d/department-%d/%s/payment-%d/webhooks/%s-%s',
                $payment->organization_id,
                $payment->department_id,
                $capturedAt->format('Y/m/d'),
                $payment->id,
                $status,
                Str::lower(Str::random(8))
            );
            $requestPath = $directory.'/request.json';
            $responsePath = $directory.'/response.json';
            $options = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $requestDocument = [
                'captured_at' => $capturedAt->toISOString(),
                'direction' => 'PagBank -> sistema',
                'method' => strtoupper($method),
                'url' => $this->sanitizeHomologationValue($url),
                'headers' => $this->sanitizeHomologationValue($requestHeaders),
                'body' => $this->sanitizeHomologationValue($payload),
            ];
            $responseDocument = [
                'captured_at' => $capturedAt->toISOString(),
                'direction' => 'sistema -> PagBank',
                'http_status' => $responseStatus,
                'headers' => ['Content-Type' => 'application/json'],
                'body' => $this->sanitizeHomologationValue($responseBody),
                'payment_status_after_processing' => $payment->fresh()->status,
            ];
            $requestStored = Storage::disk('local')->put($requestPath, (string) json_encode($requestDocument, $options));
            $responseStored = Storage::disk('local')->put($responsePath, (string) json_encode($responseDocument, $options));

            if (! $requestStored || ! $responseStored) {
                throw new RuntimeException('O disco local recusou a gravacao do webhook de homologacao.');
            }

            $artifact = [
                'status' => strtoupper($receivedStatus),
                'request_path' => $requestPath,
                'response_path' => $responsePath,
                'captured_at' => $capturedAt->toISOString(),
            ];
            $providerPayload = $payment->fresh()->provider_payload ?? [];
            $homologation = $providerPayload['local_homologation'] ?? ['disk' => 'local'];
            $webhooks = is_array($homologation['webhooks'] ?? null) ? $homologation['webhooks'] : [];
            $webhooks[] = $artifact;
            $homologation['disk'] = 'local';
            $homologation['webhooks'] = array_slice($webhooks, -20);

            if (strtoupper($receivedStatus) === 'PAID') {
                $homologation['paid_webhook_request_path'] = $requestPath;
                $homologation['paid_webhook_response_path'] = $responsePath;
                $homologation['paid_webhook_captured_at'] = $capturedAt->toISOString();
            }

            $providerPayload['local_homologation'] = $homologation;
            $payment->forceFill(['provider_payload' => $providerPayload])->save();

            Log::info('PagBank webhook homologation artifacts stored.', [
                'payment_id' => $payment->id,
                'received_status' => strtoupper($receivedStatus),
                'request_path' => $requestPath,
                'response_path' => $responsePath,
            ]);

            return $artifact;
        } catch (Throwable $exception) {
            Log::warning('PagBank webhook homologation artifacts could not be stored.', [
                'payment_id' => $payment->id,
                'received_status' => strtoupper($receivedStatus),
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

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
        $endpoint = rtrim($settings['base_url'], '/').'/orders';
        $phone = $this->normalizePhone($payer['cellphone'] ?? '');

        if ($phone === null) {
            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca PIX no provider. Telefone do solicitante invalido para o PagBank.',
                422,
                null,
                $endpoint,
                'telefone invalido'
            );
        }

        $payload = [
            'reference_id' => $externalReference,
            'customer' => [
                'name' => trim((string) ($payer['name'] ?? '')),
                'email' => trim((string) ($payer['email'] ?? '')),
                'tax_id' => preg_replace('/\D+/', '', (string) ($payer['tax_id'] ?? '')) ?: '',
                'phones' => [[
                    'country' => $phone['country'],
                    'area' => $phone['area'],
                    'number' => $phone['number'],
                    'type' => 'MOBILE',
                ]],
            ],
            'items' => $this->buildItemsPayload($description, $amount, $cartItems),
            'charges' => [[
                'reference_id' => $externalReference,
                'description' => Str::limit($description, 64, ''),
                'amount' => [
                    'value' => $amount,
                    'currency' => 'BRL',
                ],
                'payment_method' => [
                    'type' => 'PIX',
                    'pix' => [
                        'expiration_date' => Carbon::now()->addSeconds($settings['expires_in'])->toIso8601String(),
                    ],
                ],
            ]],
            'notification_urls' => [$this->webhookUrl($department)],
        ];

        $body = $this->postOrder($department, $endpoint, $payload, $conversation->organization_id, [
            'department_id' => $department->id,
            'conversation_id' => $conversation->id,
            'provider' => $department->payment_provider,
            'amount' => $amount,
            'description' => $description,
            'payer_email' => $payer['email'] ?? null,
            'payer_tax_id' => $payer['tax_id'] ?? null,
            'flow' => 'pix',
        ]);

        $qrCode = $this->extractPixQrCode($body);

        if (! is_array($qrCode) || blank($qrCode['text'] ?? null)) {
            $chargeStatus = strtoupper((string) ($body['charges'][0]['status'] ?? ''));
            $declined = $chargeStatus === 'DECLINED';

            throw new PaymentProviderChargeException(
                $declined
                    ? 'O PagBank recusou a tentativa de pagamento PIX.'
                    : 'O PagBank criou o pedido, mas nao retornou os dados do QR Code PIX.',
                200,
                $body,
                $endpoint,
                $declined ? 'payment declined' : 'qr code ausente'
            );
        }

        $body['local_pix_copy_paste'] = $qrCode['text'];
        $body['local_pix_expiration_date'] = $qrCode['expiration_date'] ?? null;

        Log::info('PagBank PIX order created successfully.', [
            'organization_id' => $conversation->organization_id,
            'department_id' => $department->id,
            'conversation_id' => $conversation->id,
            'order_id' => $body['id'] ?? null,
            'reference_id' => $body['reference_id'] ?? $externalReference,
            'qr_code_id' => $qrCode['id'] ?? null,
        ]);

        try {
            $pngBinary = $this->fetchQrCodeBinary($settings['api_key'], $this->extractQrLink($qrCode, 'QRCODE.PNG'));
            $body['local_qr_code_base64'] = base64_encode($pngBinary);
        } catch (Throwable $exception) {
            // The PIX text is enough to complete payment. A PNG failure must not
            // discard an order that PagBank has already created successfully.
            $body['local_qr_code_base64'] = null;

            Log::warning('PagBank PIX QR Code image could not be downloaded; continuing with copy-and-paste code.', [
                'organization_id' => $conversation->organization_id,
                'department_id' => $department->id,
                'conversation_id' => $conversation->id,
                'order_id' => $body['id'] ?? null,
                'qr_code_id' => $qrCode['id'] ?? null,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }

        return $body;
    }

    public function createCreditCardCharge(
        Department $department,
        Conversation $conversation,
        array $payer,
        int $amount,
        string $description,
        string $externalReference,
        string $encryptedCard,
        int $installments = 1,
        bool $capture = true,
        array $cartItems = [],
        ?array $holder = null
    ): array {
        $settings = $this->settings($department);
        $endpoint = rtrim($settings['base_url'], '/').'/orders';
        $phone = $this->normalizePhone($payer['cellphone'] ?? '');

        if ($phone === null) {
            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca em cartao. Telefone do solicitante invalido para o PagBank.',
                422,
                null,
                $endpoint,
                'telefone invalido'
            );
        }

        $holderName = trim((string) ($holder['name'] ?? $payer['name'] ?? ''));
        $holderTaxId = preg_replace('/\D+/', '', (string) ($holder['tax_id'] ?? $payer['tax_id'] ?? '')) ?: '';
        $softDescriptor = trim((string) ($settings['credit_card_soft_descriptor'] ?? ''));

        $payload = [
            'reference_id' => $externalReference,
            'customer' => [
                'name' => trim((string) ($payer['name'] ?? '')),
                'email' => trim((string) ($payer['email'] ?? '')),
                'tax_id' => preg_replace('/\D+/', '', (string) ($payer['tax_id'] ?? '')) ?: '',
                'phones' => [[
                    'country' => $phone['country'],
                    'area' => $phone['area'],
                    'number' => $phone['number'],
                    'type' => 'MOBILE',
                ]],
            ],
            'items' => $this->buildItemsPayload($description, $amount, $cartItems),
            'charges' => [[
                'reference_id' => $externalReference.'-card',
                'description' => Str::limit($description, 140, ''),
                'amount' => [
                    'value' => $amount,
                    'currency' => 'BRL',
                ],
                'payment_method' => [
                    'type' => 'CREDIT_CARD',
                    'installments' => max(1, $installments),
                    'capture' => $capture,
                    'card' => [
                        'encrypted' => trim($encryptedCard),
                        'store' => false,
                        'holder' => array_filter([
                            'name' => $holderName !== '' ? $holderName : null,
                            'tax_id' => $holderTaxId !== '' ? $holderTaxId : null,
                        ], fn ($value) => $value !== null && $value !== ''),
                    ],
                ],
                'notification_urls' => [$this->webhookUrl($department)],
            ]],
        ];

        if ($softDescriptor !== '') {
            $payload['charges'][0]['soft_descriptor'] = Str::upper(Str::limit(Str::ascii($softDescriptor), 13, ''));
        }

        return $this->postOrder($department, $endpoint, $payload, $conversation->organization_id, [
            'department_id' => $department->id,
            'conversation_id' => $conversation->id,
            'provider' => $department->payment_provider,
            'amount' => $amount,
            'description' => $description,
            'payer_email' => $payer['email'] ?? null,
            'payer_tax_id' => $payer['tax_id'] ?? null,
            'flow' => 'credit_card',
        ]);
    }

    public function testCreditCardCharge(Department $department, array $payload): array
    {
        $endpoint = rtrim($this->settings($department)['base_url'], '/').'/orders';
        $response = $this->createCreditCardCharge(
            $department,
            new Conversation([
                'organization_id' => $department->organization_id,
            ]),
            [
                'name' => (string) $payload['payer_name'],
                'email' => (string) $payload['payer_email'],
                'tax_id' => (string) $payload['payer_tax_id'],
                'cellphone' => (string) $payload['payer_phone'],
            ],
            (int) $payload['amount'],
            (string) $payload['description'],
            'card-test-dept-'.$department->id.'-'.Str::lower(Str::random(10)),
            (string) $payload['encrypted_card'],
            (int) ($payload['installments'] ?? 1),
            (bool) ($payload['capture'] ?? true),
            [],
            [
                'name' => (string) $payload['holder_name'],
                'tax_id' => (string) $payload['holder_tax_id'],
            ]
        );

        $charge = $response['charges'][0] ?? [];
        $status = strtoupper((string) ($charge['status'] ?? 'UNKNOWN'));

        return [
            'ok' => in_array($status, ['PAID', 'AUTHORIZED', 'WAITING', 'IN_ANALYSIS'], true),
            'status' => 200,
            'endpoint' => $endpoint,
            'body' => $response,
            'message' => 'Teste de cartao executado. Status retornado pelo PagBank: '.$status.'.',
            'charge_status' => $status,
        ];
    }

    public function testConnection(Department $department): array
    {
        $settings = $this->settings($department);
        $endpoint = rtrim($settings['base_url'], '/').'/public-keys/card';

        try {
            $response = Http::withToken($settings['api_key'])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->get($endpoint);

            if ($response->status() === 404) {
                $endpoint = rtrim($settings['base_url'], '/').'/public-keys';
                $response = Http::withToken($settings['api_key'])
                    ->acceptJson()
                    ->asJson()
                    ->connectTimeout(10)
                    ->timeout(20)
                    ->post($endpoint, [
                        'type' => 'card',
                    ]);
            }

            $body = $response->json() ?? ['raw' => $response->body()];
            $ok = $response->successful() && filled($body['public_key'] ?? null);
            $message = $ok
                ? 'Token aceito pelo PagBank e comunicacao validada com sucesso.'
                : $this->summarizeFailedTestResponse($response->status(), $body);

            $result = [
                'ok' => $ok,
                'status' => $response->status(),
                'body' => $body,
                'endpoint' => $endpoint,
                'message' => $message,
            ];

            if (! $ok) {
                Log::warning('PagBank payment provider test failed response.', [
                    'department_id' => $department->id,
                    'organization_id' => $department->organization_id,
                    'provider' => $department->payment_provider,
                    'status' => $response->status(),
                    'endpoint' => $endpoint,
                    'raw_response' => $body,
                ]);

                return $result;
            }

            $result['card_public_key'] = (string) ($body['public_key'] ?? '');
            $result['card_public_key_created_at'] = $body['created_at'] ?? null;
            $result['message'] .= ' Chave publica de cartao validada com sucesso.';

            return $result;
        } catch (Throwable $exception) {
            Log::warning('PagBank payment provider test failed.', [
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

    public function getCardPublicKey(Department $department): array
    {
        $settings = $this->settings($department);
        $endpoint = rtrim($settings['base_url'], '/').'/public-keys/card';

        try {
            $response = Http::withToken($settings['api_key'])
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(20)
                ->get($endpoint);
        } catch (Throwable $exception) {
            throw new RuntimeException('Nao foi possivel consultar a chave publica de cartao do PagBank.');
        }

        $body = $response->json() ?? ['raw' => $response->body()];

        if (! $response->successful() || blank($body['public_key'] ?? null)) {
            $providerMessage = $this->extractProviderErrorMessage($body);

            throw new PaymentProviderChargeException(
                'Nao foi possivel consultar a chave publica de cartao do PagBank.'
                .($providerMessage ? ' '.$providerMessage : ''),
                $response->status(),
                $body,
                $endpoint,
                $providerMessage,
            );
        }

        return [
            'public_key' => (string) $body['public_key'],
            'created_at' => $body['created_at'] ?? null,
        ];
    }

    public function settings(Department $department): array
    {
        $settings = $department->payment_settings ?? [];
        $environment = strtolower(trim((string) ($settings['environment'] ?? 'production')));
        $environment = in_array($environment, ['sandbox', 'production'], true)
            ? $environment
            : 'production';
        $defaultBaseUrl = $environment === 'sandbox'
            ? (string) config('services.pagbank.sandbox_base_url', 'https://sandbox.api.pagseguro.com')
            : (string) config('services.pagbank.base_url', 'https://api.pagseguro.com');
        $connectToken = $this->connectService->accessToken($department);

        return [
            'environment' => $environment,
            'base_url' => rtrim((string) ($settings['base_url'] ?? $defaultBaseUrl), '/'),
            'api_key' => filled($connectToken) ? $connectToken : trim((string) ($settings['api_key'] ?? '')),
            'credential_mode' => filled($connectToken) ? 'connect' : 'direct',
            'webhook_secret' => trim((string) ($settings['webhook_secret'] ?? '')),
            'expires_in' => max(300, (int) ($settings['expires_in'] ?? 3600)),
            'default_amount' => max(0, (int) ($settings['default_amount'] ?? 0)),
            'default_description' => trim((string) ($settings['default_description'] ?? '')),
            'pix_enabled' => (bool) ($settings['pix_enabled'] ?? true),
            'credit_card_enabled' => (bool) ($settings['credit_card_enabled'] ?? false),
            'credit_card_capture' => (bool) ($settings['credit_card_capture'] ?? true),
            'credit_card_installments_max' => max(1, (int) ($settings['credit_card_installments_max'] ?? 1)),
            'credit_card_soft_descriptor' => trim((string) ($settings['credit_card_soft_descriptor'] ?? '')),
            'card_public_key' => filled($settings['card_public_key'] ?? null) ? (string) $settings['card_public_key'] : null,
            'card_public_key_created_at' => $settings['card_public_key_created_at'] ?? null,
        ];
    }

    public function storeQrCodePng(ConversationPayment $payment, string $base64Image): array
    {
        $binary = base64_decode($base64Image, true);

        if (! is_string($binary) || $binary === '') {
            throw new RuntimeException('QR Code retornado pelo provider esta invalido.');
        }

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

    public function extractProviderErrorMessage(mixed $body): ?string
    {
        if (! is_array($body)) {
            return null;
        }

        $candidates = [
            $body['error_messages'][0]['description'] ?? null,
            $body['error_messages'][0]['message'] ?? null,
            $body['message'] ?? null,
            $body['error'] ?? null,
            $body['details'][0]['description'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return 'Detalhe do provider: '.trim($candidate);
            }
        }

        return null;
    }

    private function webhookUrl(Department $department): string
    {
        $baseUrl = route('webhooks.pagbank');
        $secret = trim((string) (($department->payment_settings ?? [])['webhook_secret'] ?? ''));

        if ($secret === '') {
            return $baseUrl;
        }

        return $baseUrl.'?secret='.urlencode($secret);
    }

    private function buildItemsPayload(string $description, int $amount, array $cartItems): array
    {
        if ($cartItems !== []) {
            return collect($cartItems)
                ->map(function (array $item, int $index) {
                    return [
                        'reference_id' => 'item-'.($index + 1),
                        'name' => Str::limit((string) ($item['name'] ?? 'Produto'), 120, ''),
                        'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
                        'unit_amount' => max(1, (int) ($item['unit_amount'] ?? 0)),
                    ];
                })
                ->values()
                ->all();
        }

        return [[
            'reference_id' => 'item-1',
            'name' => Str::limit($description, 120, ''),
            'quantity' => 1,
            'unit_amount' => $amount,
        ]];
    }

    private function normalizePhone(string $value): ?array
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (strlen($digits) === 10 || strlen($digits) === 11) {
            $digits = '55'.$digits;
        }

        if ((strlen($digits) !== 12 && strlen($digits) !== 13) || ! str_starts_with($digits, '55')) {
            return null;
        }

        return [
            'country' => '55',
            'area' => substr($digits, 2, 2),
            'number' => substr($digits, 4),
        ];
    }

    private function extractQrLink(array $qrCode, string $rel): ?string
    {
        $link = collect($qrCode['links'] ?? [])
            ->first(fn ($item) => is_array($item) && strtoupper((string) ($item['rel'] ?? '')) === $rel);

        return is_array($link) ? ($link['href'] ?? null) : null;
    }

    private function extractPixQrCode(array $body): ?array
    {
        $charge = $body['charges'][0] ?? null;

        if (is_array($charge) && is_array($charge['qr_code'] ?? null)) {
            return array_merge($charge['qr_code'], [
                'links' => $charge['links'] ?? [],
                'expiration_date' => $charge['payment_method']['pix']['expiration_date'] ?? null,
                'status' => $charge['status'] ?? null,
            ]);
        }

        $legacyQrCode = $body['qr_codes'][0] ?? null;

        return is_array($legacyQrCode) ? $legacyQrCode : null;
    }

    private function fetchQrCodeBinary(string $apiKey, ?string $href): string
    {
        if (blank($href)) {
            throw new RuntimeException('Link do QR Code nao retornado pelo PagBank.');
        }

        $response = Http::withToken($apiKey)
            ->accept('image/png')
            ->connectTimeout(10)
            ->timeout(20)
            ->get((string) $href);

        if (! $response->successful()) {
            throw new RuntimeException('Nao foi possivel baixar o QR Code do PagBank.');
        }

        $binary = $response->body();

        if ($binary === '') {
            throw new RuntimeException('QR Code vazio retornado pelo PagBank.');
        }

        return $binary;
    }

    private function postOrder(
        Department $department,
        string $endpoint,
        array $payload,
        ?int $organizationId,
        array $context
    ): array {
        $settings = $this->settings($department);
        $idempotencyKey = filled($payload['reference_id'] ?? null)
            ? substr(hash('sha256', (string) $payload['reference_id']), 0, 64)
            : (string) Str::uuid();

        try {
            $response = Http::withToken($settings['api_key'])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout(30)
                ->withHeaders([
                    'x-idempotency-key' => $idempotencyKey,
                ])
                ->post($endpoint, $payload);
        } catch (Throwable $exception) {
            $this->storeHomologationArtifacts(
                $department,
                $organizationId,
                $endpoint,
                $payload,
                $idempotencyKey,
                null,
                [],
                null,
                $exception->getMessage()
            );

            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca no provider.',
                null,
                null,
                $endpoint,
                null,
            );
        }

        $body = $response->json() ?? ['raw' => $response->body()];
        $homologationArtifacts = $this->storeHomologationArtifacts(
            $department,
            $organizationId,
            $endpoint,
            $payload,
            $idempotencyKey,
            $response->status(),
            $response->headers(),
            $body
        );

        if ($homologationArtifacts !== null) {
            $body['local_homologation'] = $homologationArtifacts;
        }

        if (! $response->successful() || blank($body['id'] ?? null)) {
            Log::warning('PagBank order creation failed.', array_merge($context, [
                'organization_id' => $organizationId,
                'endpoint' => $endpoint,
                'status' => $response->status(),
                'response' => $body,
            ]));

            $providerMessage = $this->extractProviderErrorMessage($body);

            throw new PaymentProviderChargeException(
                'Nao foi possivel criar a cobranca no provider.'
                .($providerMessage ? ' '.$providerMessage : ''),
                $response->status(),
                $body,
                $endpoint,
                $providerMessage,
            );
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $responseHeaders
     * @param  array<string, mixed>|null  $responseBody
     * @return array<string, string>|null
     */
    private function storeHomologationArtifacts(
        Department $department,
        ?int $organizationId,
        string $endpoint,
        array $payload,
        string $idempotencyKey,
        ?int $responseStatus,
        array $responseHeaders,
        ?array $responseBody,
        ?string $transportError = null
    ): ?array {
        try {
            $capturedAt = now();
            $reference = Str::slug((string) ($payload['reference_id'] ?? 'sem-referencia')) ?: 'sem-referencia';
            $directory = sprintf(
                'pagbank-homologation/org-%d/department-%d/%s/%s-%s',
                (int) ($organizationId ?? $department->organization_id),
                $department->id,
                $capturedAt->format('Y/m/d'),
                $reference,
                Str::lower(Str::random(8))
            );
            $requestPath = $directory.'/request.json';
            $responsePath = $directory.'/response.json';
            $requestDocument = [
                'captured_at' => $capturedAt->toISOString(),
                'environment' => $this->settings($department)['environment'],
                'method' => 'POST',
                'url' => $endpoint,
                'headers' => [
                    'Authorization' => 'Bearer [REMOVIDO]',
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'x-idempotency-key' => $idempotencyKey,
                ],
                'body' => $this->sanitizeHomologationValue($payload),
            ];
            $responseDocument = [
                'captured_at' => $capturedAt->toISOString(),
                'http_status' => $responseStatus,
                'headers' => $this->sanitizeHomologationValue($responseHeaders),
                'body' => $this->sanitizeHomologationValue($responseBody),
                'transport_error' => $transportError,
            ];
            $options = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
            $requestStored = Storage::disk('local')->put($requestPath, (string) json_encode($requestDocument, $options));
            $responseStored = Storage::disk('local')->put($responsePath, (string) json_encode($responseDocument, $options));

            if (! $requestStored || ! $responseStored) {
                throw new RuntimeException('O disco local recusou a gravacao dos arquivos de homologacao.');
            }

            Log::info('PagBank homologation artifacts stored.', [
                'organization_id' => $organizationId,
                'department_id' => $department->id,
                'reference_id' => $payload['reference_id'] ?? null,
                'request_path' => $requestPath,
                'response_path' => $responsePath,
            ]);

            return [
                'disk' => 'local',
                'request_path' => $requestPath,
                'response_path' => $responsePath,
                'captured_at' => $capturedAt->toISOString(),
            ];
        } catch (Throwable $exception) {
            Log::warning('PagBank homologation artifacts could not be stored.', [
                'organization_id' => $organizationId,
                'department_id' => $department->id,
                'reference_id' => $payload['reference_id'] ?? null,
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function sanitizeHomologationValue(mixed $value, ?string $key = null): mixed
    {
        $sensitiveKeys = [
            'authorization',
            'api_key',
            'x-api-key',
            'token',
            'access_token',
            'refresh_token',
            'client_secret',
            'x_client_secret',
            'webhook_secret',
            'x-webhook-secret',
            'encrypted',
            'security_code',
            'cookie',
            'set-cookie',
        ];

        if ($key !== null && in_array(Str::lower($key), $sensitiveKeys, true)) {
            return '[REMOVIDO]';
        }

        if (is_array($value)) {
            return collect($value)
                ->mapWithKeys(fn ($item, $itemKey) => [
                    $itemKey => $this->sanitizeHomologationValue($item, is_string($itemKey) ? $itemKey : null),
                ])
                ->all();
        }

        if (is_string($value)) {
            return preg_replace('/([?&]secret=)[^&]+/i', '$1[REMOVIDO]', $value) ?? $value;
        }

        return $value;
    }

    private function summarizeFailedTestResponse(int $status, mixed $body): string
    {
        $providerMessage = $this->extractProviderErrorMessage($body);

        return match ($status) {
            401, 403 => 'Token invalido, sem permissao ou bloqueado no PagBank (HTTP '.$status.').'
                .($providerMessage ? ' '.$providerMessage : ''),
            400, 422 => 'PagBank recusou a validacao por payload invalido (HTTP '.$status.').'
                .($providerMessage ? ' '.$providerMessage : ''),
            404 => 'Token aceito, mas o recurso de validacao nao foi encontrado. A comunicacao basica com o PagBank parece estar funcionando.'
                .($providerMessage ? ' '.$providerMessage : ''),
            429 => 'PagBank recusou o teste por limite de requisicoes (HTTP 429). Tente novamente em instantes.'
                .($providerMessage ? ' '.$providerMessage : ''),
            default => 'PagBank respondeu com falha ao validar a comunicacao (HTTP '.$status.').'
                .($providerMessage ? ' '.$providerMessage : ''),
        };
    }

    private function summarizeFailedTestException(Throwable $exception): string
    {
        $message = $exception->getMessage();

        if (str_contains(Str::lower($message), 'timed out')) {
            return 'Tempo limite excedido ao tentar validar a comunicacao com o PagBank.';
        }

        return 'Nao foi possivel validar a comunicacao com o PagBank agora. Verifique rede, firewall, DNS e a Base URL configurada.';
    }
}
