<?php

namespace App\Services\Payments;

use App\Models\Conversation;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\FiscalDocument;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AsaasService
{
    public function createCharge(
        Department $department,
        Conversation $conversation,
        array $payer,
        int $amount,
        string $description,
        string $externalReference,
        array $cartItems = []
    ): array {
        $settings = $this->settings($department);
        $customerId = $this->findOrCreateCustomer($department, $payer, $externalReference);
        $billingType = $this->billingType($department);

        try {
            $response = $this->client($settings)->post($settings['base_url'].'/payments', [
                'customer' => $customerId,
                'billingType' => $billingType,
                'value' => round($amount / 100, 2),
                'dueDate' => now()->addSeconds($settings['expires_in'])->toDateString(),
                'description' => Str::limit($description, 500, ''),
                'externalReference' => $externalReference,
            ]);
        } catch (Throwable $exception) {
            throw new PaymentProviderChargeException('Não foi possível criar a cobrança no serviço financeiro.', null, null, $settings['base_url'].'/payments', null);
        }

        $body = $response->json() ?? [];
        if (! $response->successful() || blank($body['id'] ?? null)) {
            throw new PaymentProviderChargeException(
                'Não foi possível criar a cobrança no serviço financeiro.'.$this->providerError($body),
                $response->status(),
                $body,
                $settings['base_url'].'/payments',
                $this->providerError($body)
            );
        }

        $body['local_customer_id'] = $customerId;
        $body['local_payment_method'] = strtolower($billingType);
        $body['local_expiration_date'] = now()->addSeconds($settings['expires_in'])->toIso8601String();

        if ($billingType === 'PIX') {
            $qrResponse = $this->client($settings)->get($settings['base_url'].'/payments/'.$body['id'].'/pixQrCode');
            if ($qrResponse->successful()) {
                $qr = $qrResponse->json() ?? [];
                $body['local_pix_copy_paste'] = $qr['payload'] ?? null;
                $body['local_qr_code_base64'] = $qr['encodedImage'] ?? null;
                $body['local_pix_expiration_date'] = $qr['expirationDate'] ?? null;
            }
        }

        Log::info('Payment created through financial adapter.', [
            'provider' => 'asaas',
            'organization_id' => $conversation->organization_id,
            'department_id' => $department->id,
            'conversation_id' => $conversation->id,
            'provider_payment_id' => $body['id'],
            'billing_type' => $billingType,
        ]);

        return $body;
    }

    public function testConnection(Department $department): array
    {
        $settings = $this->settings($department);
        try {
            $response = $this->client($settings)->get($settings['base_url'].'/customers', ['limit' => 1]);
            $body = $response->json() ?? [];

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'body' => $body,
                'endpoint' => $settings['base_url'].'/customers',
                'message' => $response->successful() ? 'Conta de recebimento validada com sucesso.' : 'A credencial da conta de recebimento foi recusada (HTTP '.$response->status().').',
            ];
        } catch (Throwable $exception) {
            return ['ok' => false, 'status' => null, 'body' => null, 'endpoint' => $settings['base_url'].'/customers', 'message' => 'Não foi possível conectar à conta de recebimento.'];
        }
    }

    public function configureWebhook(Department $department): array
    {
        $department->loadMissing('organization');
        $settings = $this->settings($department);
        if (strlen($settings['webhook_secret']) < 32) {
            throw new RuntimeException('Configure um segredo de confirmação com pelo menos 32 caracteres.');
        }
        $email = $department->notification_email ?: $department->organization?->email;
        if (blank($email)) {
            throw new RuntimeException('Cadastre um e-mail financeiro na empresa ou no departamento.');
        }

        $name = 'FeliTalk org-'.$department->organization_id.' dept-'.$department->id;
        $list = $this->client($settings)->get($settings['base_url'].'/webhooks');
        $existing = collect(data_get($list->json(), 'data', $list->json() ?? []))
            ->first(fn ($webhook) => is_array($webhook) && ($webhook['name'] ?? null) === $name);
        $payload = [
            'name' => $name,
            'url' => rtrim((string) config('app.url'), '/').'/webhooks/asaas',
            'email' => $email,
            'enabled' => true,
            'interrupted' => false,
            'apiVersion' => 3,
            'authToken' => $settings['webhook_secret'],
            'sendType' => 'SEQUENTIALLY',
            'events' => [
                'PAYMENT_RECEIVED',
                'PAYMENT_CONFIRMED',
                'PAYMENT_OVERDUE',
                'PAYMENT_DELETED',
                'PAYMENT_REFUNDED',
                'PAYMENT_REFUND_IN_PROGRESS',
                'PAYMENT_REPROVED_BY_RISK_ANALYSIS',
            ],
        ];
        $response = filled($existing['id'] ?? null)
            ? $this->client($settings)->put($settings['base_url'].'/webhooks/'.$existing['id'], $payload)
            : $this->client($settings)->post($settings['base_url'].'/webhooks', $payload);
        $body = $response->json() ?? [];
        if (! $response->successful() || blank($body['id'] ?? $existing['id'] ?? null)) {
            throw new RuntimeException('Não foi possível registrar o webhook financeiro.'.$this->providerError($body));
        }

        return ['id' => $body['id'] ?? $existing['id'], 'url' => $payload['url'], 'updated' => filled($existing['id'] ?? null)];
    }

    public function scheduleFiscalDocument(ConversationPayment $payment): ?FiscalDocument
    {
        $payment->loadMissing(['department', 'conversation.organization']);
        $settings = $this->settings($payment->department);
        if (! $settings['fiscal_enabled'] || $payment->provider !== 'asaas') {
            return null;
        }

        $document = FiscalDocument::query()->firstOrCreate(
            ['external_reference' => 'payment-'.$payment->id],
            [
                'organization_id' => $payment->organization_id,
                'conversation_payment_id' => $payment->id,
                'provider' => 'asaas',
                'status' => 'pending',
                'amount' => $payment->amount,
                'effective_date' => now()->toDateString(),
                'service_description' => $settings['fiscal_service_description'],
            ]
        );
        if ($document->provider_document_id || $document->status === 'authorized') {
            return $document;
        }

        try {
            $response = $this->client($settings)->post($settings['base_url'].'/invoices', [
                'payment' => $payment->provider_payment_id,
                'serviceDescription' => $settings['fiscal_service_description'],
                'observations' => $settings['fiscal_observations'],
                'externalReference' => $document->external_reference,
                'value' => round($payment->amount / 100, 2),
                'deductions' => 0,
                'effectiveDate' => now()->toDateString(),
                'municipalServiceCode' => $settings['fiscal_service_code'],
                'municipalServiceName' => $settings['fiscal_service_name'],
                'taxes' => ['retainIss' => false, 'iss' => 0, 'cofins' => 0, 'csll' => 0, 'inss' => 0, 'ir' => 0, 'pis' => 0],
            ]);
            $body = $response->json() ?? [];
            $document->update([
                'provider_document_id' => $body['id'] ?? null,
                'status' => $response->successful() ? strtolower((string) ($body['status'] ?? 'scheduled')) : 'error',
                'error_message' => $response->successful() ? null : $this->providerError($body),
                'provider_payload' => ['id' => $body['id'] ?? null, 'status' => $body['status'] ?? null],
            ]);
        } catch (Throwable $exception) {
            report($exception);
            $document->update(['status' => 'error', 'error_message' => 'Falha de comunicação ao agendar a nota fiscal.']);
        }

        return $document->fresh();
    }

    public function settings(Department $department): array
    {
        $settings = $department->payment_settings ?? [];
        $credentials = $department->payment_credentials ?? [];
        $environment = ($settings['environment'] ?? 'production') === 'sandbox' ? 'sandbox' : 'production';

        return [
            'base_url' => rtrim((string) ($settings['base_url'] ?? ($environment === 'sandbox' ? config('services.asaas.sandbox_base_url') : config('services.asaas.base_url'))), '/'),
            'api_key' => trim((string) ($credentials['api_key'] ?? $settings['api_key'] ?? '')),
            'webhook_secret' => trim((string) ($credentials['webhook_secret'] ?? $settings['webhook_secret'] ?? '')),
            'environment' => $environment,
            'expires_in' => max(300, (int) ($settings['expires_in'] ?? 3600)),
            'fiscal_enabled' => (bool) ($settings['fiscal_enabled'] ?? false),
            'fiscal_service_code' => trim((string) ($settings['fiscal_service_code'] ?? '')),
            'fiscal_service_name' => trim((string) ($settings['fiscal_service_name'] ?? '')),
            'fiscal_service_description' => trim((string) ($settings['fiscal_service_description'] ?? 'Prestação de serviços')),
            'fiscal_observations' => trim((string) ($settings['fiscal_observations'] ?? 'Pagamento processado pelo FeliTalk.')),
        ];
    }

    private function findOrCreateCustomer(Department $department, array $payer, string $externalReference): string
    {
        $settings = $this->settings($department);
        $document = preg_replace('/\D+/', '', (string) ($payer['tax_id'] ?? ''));
        $search = $this->client($settings)->get($settings['base_url'].'/customers', ['cpfCnpj' => $document, 'limit' => 1]);
        $existingId = data_get($search->json(), 'data.0.id');
        if (filled($existingId)) {
            return (string) $existingId;
        }

        $response = $this->client($settings)->post($settings['base_url'].'/customers', [
            'name' => $payer['name'],
            'email' => $payer['email'],
            'mobilePhone' => preg_replace('/\D+/', '', (string) ($payer['cellphone'] ?? '')),
            'cpfCnpj' => $document,
            'externalReference' => 'contact-'.$department->organization_id.'-'.$externalReference,
            'notificationDisabled' => false,
        ]);
        $body = $response->json() ?? [];
        if (! $response->successful() || blank($body['id'] ?? null)) {
            throw new PaymentProviderChargeException('Não foi possível cadastrar o pagador no serviço financeiro.'.$this->providerError($body), $response->status(), $body, $settings['base_url'].'/customers', $this->providerError($body));
        }

        return (string) $body['id'];
    }

    private function billingType(Department $department): string
    {
        $enabled = collect([
            'PIX' => $department->paymentMethodEnabled('pix'),
            'CREDIT_CARD' => $department->paymentMethodEnabled('credit_card'),
            'BOLETO' => $department->paymentMethodEnabled('boleto'),
        ])->filter()->keys()->values();

        if ($enabled->isEmpty()) {
            throw new RuntimeException('Nenhuma forma de pagamento está habilitada.');
        }

        return $enabled->count() === 1 ? $enabled->first() : 'UNDEFINED';
    }

    private function client(array $settings): PendingRequest
    {
        if ($settings['api_key'] === '') {
            throw new RuntimeException('Credencial da conta de recebimento não configurada.');
        }

        return Http::withHeaders(['access_token' => $settings['api_key'], 'User-Agent' => 'FeliTalk/1.0'])
            ->acceptJson()->asJson()->connectTimeout(10)->timeout(30);
    }

    private function providerError(array $body): string
    {
        $message = data_get($body, 'errors.0.description') ?? data_get($body, 'errors.0.code');

        return filled($message) ? ' Detalhe: '.Str::limit((string) $message, 300, '') : '';
    }
}
