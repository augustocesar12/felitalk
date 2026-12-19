<?php

namespace App\Services\DigitalSales;

use App\Jobs\SendDigitalAccessEmail;
use App\Models\Department;
use App\Models\DigitalAccessGrant;
use App\Models\DigitalOrder;
use App\Services\Payments\AsaasService;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class DigitalAsaasService
{
    public function __construct(private AsaasService $asaas) {}

    private function settings(Department $department): array
    {
        if (! $department->payment_enabled || $department->payment_provider !== 'asaas'
            || ! $department->paymentProviderIsValidated() || ! $department->hasAnyPaymentMethodEnabled()) {
            throw new RuntimeException('Configure uma conta Asaas validada no departamento.');
        }
        $settings = $this->asaas->settings($department);
        $base = $settings['environment'] === 'sandbox'
            ? config('services.asaas.sandbox_base_url') : config('services.asaas.base_url');
        if (! is_string($base) || ! str_starts_with($base, 'https://')
            || $settings['api_key'] === '' || strlen($settings['webhook_secret']) < 32) {
            throw new RuntimeException('Configure a chave e o segredo do webhook Asaas.');
        }
        $settings['base_url'] = rtrim($base, '/');

        return $settings;
    }

    private function client(array $settings): PendingRequest
    {
        return Http::withHeaders(['access_token' => $settings['api_key'], 'User-Agent' => 'FeliTalk/1.0'])
            ->acceptJson()->asJson()->withoutRedirecting()->connectTimeout(5)->timeout(20);
    }

    public function createCharge(DigitalOrder $order, Department $department, string $document): DigitalOrder
    {
        if ((int) $department->organization_id !== (int) $order->organization_id) {
            throw new RuntimeException('Departamento inválido.');
        }
        $settings = $this->settings($department);

        return Cache::lock('digital-charge:'.$order->id, 90)->block(5, function () use ($order, $department, $document, $settings) {
            $order = DB::transaction(function () use ($order, $department) {
                $locked = DigitalOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($locked->provider_payment_id) {
                    return $locked;
                }
                if ($locked->status !== 'pending' || ! $locked->buyer_email) {
                    throw new RuntimeException('Pedido indisponível para cobrança Asaas.');
                }
                if ($locked->payment_department_id && (int) $locked->payment_department_id !== (int) $department->id) {
                    throw new RuntimeException('Pedido já vinculado a outro departamento.');
                }
                $locked->update(['payment_department_id' => $department->id, 'payment_provider' => 'asaas']);

                return $locked;
            });
            if ($order->provider_payment_id) {
                return $order;
            }
            $reference = 'digital-'.$order->public_id;
            // Recover a charge created before a network timeout.
            $lookup = $this->client($settings)->get($settings['base_url'].'/payments', ['externalReference' => $reference, 'limit' => 2]);
            $lookup->throw();
            $matches = $lookup->json('data', []);
            if (count($matches) > 1) {
                throw new RuntimeException('Cobranças duplicadas. Verifique o pedido no Asaas.');
            }
            $charge = $matches[0] ?? null;
            if (! $charge) {
                $buyerRef = 'digital-buyer-'.$order->public_id;
                $customers = $this->client($settings)->get($settings['base_url'].'/customers', ['externalReference' => $buyerRef, 'limit' => 1]);
                $customers->throw();
                $customerId = $customers->json('data.0.id');
                if (! $customerId) {
                    $customer = $this->client($settings)->post($settings['base_url'].'/customers', [
                        'name' => $order->buyer_name,
                        'email' => $order->buyer_email,
                        'cpfCnpj' => preg_replace('/\D+/', '', $document),
                        'mobilePhone' => preg_replace('/\D+/', '', (string) $order->buyer_phone) ?: null,
                        'externalReference' => $buyerRef,
                    ]);
                    $customer->throw();
                    $customerId = $customer->json('id');
                }
                if (! $customerId) {
                    throw new RuntimeException('Cliente não criado no Asaas.');
                }
                $response = $this->client($settings)->post($settings['base_url'].'/payments', [
                    'customer' => $customerId,
                    'billingType' => 'UNDEFINED',
                    'value' => round($order->total_cents / 100, 2),
                    'dueDate' => now()->addDays(3)->toDateString(),
                    'description' => 'Materiais digitais — pedido '.$order->public_id,
                    'externalReference' => $reference,
                ]);
                $response->throw();
                $charge = $response->json();
            }
            $url = (string) ($charge['invoiceUrl'] ?? '');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if (empty($charge['id']) || ($charge['externalReference'] ?? null) !== $reference
                || (int) round(($charge['value'] ?? 0) * 100) !== $order->total_cents
                || ! str_starts_with($url, 'https://') || ! ($host === 'asaas.com' || str_ends_with($host, '.asaas.com'))) {
                throw new RuntimeException('Resposta de cobrança inválida. Verifique o Asaas antes de tentar novamente.');
            }
            $order->update(['provider_payment_id' => $charge['id'], 'payment_url' => $url]);

            return $order;
        });
    }

    public function handleWebhook(DigitalOrder $order, string $token, string $paymentId): void
    {
        $department = Department::where('organization_id', $order->organization_id)
            ->findOrFail($order->payment_department_id);
        $settings = $this->settings($department);
        abort_unless(hash_equals($settings['webhook_secret'], $token), 403);
        abort_unless($order->provider_payment_id && hash_equals($order->provider_payment_id, $paymentId), 503);

        // Serialize provider reconciliation and local transitions for out-of-order notifications.
        Cache::lock('digital-reconcile:'.$order->id, 60)->block(5, function () use ($order, $paymentId, $settings) {
            $response = $this->client($settings)->get($settings['base_url'].'/payments/'.rawurlencode($paymentId));
            $response->throw();
            $payment = $response->json();
            if (($payment['id'] ?? null) !== $paymentId
                || ($payment['externalReference'] ?? null) !== 'digital-'.$order->public_id
                || (int) round(($payment['value'] ?? 0) * 100) !== $order->total_cents) {
                throw new RuntimeException('Cobrança não corresponde ao pedido.');
            }
            DB::transaction(function () use ($order, $payment) {
                $locked = DigitalOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                $status = $payment['status'] ?? '';
                if (in_array($status, ['REFUNDED', 'REFUND_REQUESTED', 'REFUND_IN_PROGRESS', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL'], true)) {
                    $locked->update(['status' => 'reversed']);
                    DigitalAccessGrant::where('digital_order_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);

                    return;
                }
                if (! in_array($status, ['CONFIRMED', 'RECEIVED'], true) || $locked->status === 'reversed') {
                    return;
                }
                if ($locked->status === 'paid') {
                    return;
                }
                foreach ($locked->items as $item) {
                    DigitalAccessGrant::firstOrCreate([
                        'digital_order_id' => $locked->id,
                        'digital_product_id' => $item->digital_product_id,
                    ], [
                        'public_id' => (string) Str::uuid(),
                        'organization_id' => $locked->organization_id,
                        'buyer_email' => $locked->buyer_email,
                        'source' => 'purchase',
                    ]);
                }
                $locked->update(['status' => 'paid', 'paid_at' => now()]);
                SendDigitalAccessEmail::dispatch($locked->id)->afterCommit();
            });
        });
    }
}
