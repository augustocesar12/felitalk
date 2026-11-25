<?php

namespace App\Services\Payments;

use InvalidArgumentException;

/** Contract-only P0: no HTTP, credentials, persistence or message delivery. */
final class PagarMeV5Poc
{
    public function pixOrder(string $reference, array $items, array $customer, int $expiresInSeconds): array
    {
        $this->reference($reference);
        $this->items($items);
        if ($expiresInSeconds < 60 || $expiresInSeconds > 86400) {
            throw new InvalidArgumentException('Invalid Pix expiration.');
        }
        foreach (['name', 'email', 'document', 'phones'] as $field) {
            if (empty($customer[$field])) {
                throw new InvalidArgumentException("Missing customer {$field}.");
            }
        }

        return [
            'code' => $reference,
            'items' => array_map(fn ($item) => [
                'description' => $item['name'], 'amount' => $item['amount'], 'quantity' => $item['quantity'],
            ], $items),
            'customer' => $customer,
            'payments' => [['payment_method' => 'pix', 'pix' => ['expires_in' => $expiresInSeconds]]],
        ];
    }

    public function cardLink(string $reference, array $items, int $expiresInMinutes, int $maxInstallments): array
    {
        $this->reference($reference);
        $total = $this->items($items);
        if ($expiresInMinutes < 1 || $expiresInMinutes > 43200 || $maxInstallments < 1 || $maxInstallments > 12) {
            throw new InvalidArgumentException('Invalid link expiration or installments.');
        }

        return [
            'name' => $reference,
            'type' => 'order',
            'order_code' => $reference,
            'expires_in' => $expiresInMinutes,
            'max_paid_sessions' => 1,
            'payment_settings' => [
                'accepted_payment_methods' => ['credit_card'],
                'credit_card_settings' => [
                    'operation_type' => 'auth_and_capture',
                    'installments' => array_map(fn ($number) => ['number' => $number, 'total' => $total], range(1, $maxInstallments)),
                ],
            ],
            'cart_settings' => ['items' => array_map(fn ($item) => [
                'name' => $item['name'], 'amount' => $item['amount'], 'default_quantity' => $item['quantity'],
            ], $items)],
        ];
    }

    public function pixResponse(array $order): array
    {
        $charge = $order['charges'][0] ?? [];
        $transaction = $charge['last_transaction'] ?? [];
        foreach (['id' => $order['id'] ?? null, 'charge_id' => $charge['id'] ?? null,
            'pix_code' => $transaction['qr_code'] ?? null, 'qr_url' => $transaction['qr_code_url'] ?? null,
            'expires_at' => $transaction['expires_at'] ?? null] as $field => $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException("Missing Pix response {$field}.");
            }
        }

        return [
            'order_id' => $order['id'], 'order_code' => $order['code'] ?? null,
            'charge_id' => $charge['id'], 'transaction_id' => $transaction['id'] ?? null,
            'pix_copy_paste' => $transaction['qr_code'], 'qr_code_url' => $transaction['qr_code_url'],
            'expires_at' => $transaction['expires_at'], 'order_status' => $order['status'] ?? null,
            'charge_status' => $charge['status'] ?? null,
        ];
    }

    public function linkResponse(array $link, string $expectedReference): array
    {
        $this->reference($expectedReference);
        if ((isset($link['order_code']) && $link['order_code'] !== $expectedReference)
            || empty($link['id']) || empty($link['url'])) {
            throw new InvalidArgumentException('Link response cannot be correlated.');
        }

        return ['link_id' => $link['id'], 'order_code' => $expectedReference,
            'url' => $link['url'], 'status' => $link['status'] ?? null];
    }

    private function reference(string $reference): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,52}$/D', $reference)) {
            throw new InvalidArgumentException('Invalid unique order reference.');
        }
    }

    private function items(array $items): int
    {
        if ($items === []) {
            throw new InvalidArgumentException('Empty cart.');
        }
        $total = 0;
        foreach ($items as $item) {
            if (! is_string($item['name'] ?? null) || trim($item['name']) === ''
                || ! is_int($item['amount'] ?? null) || $item['amount'] < 1
                || ! is_int($item['quantity'] ?? null) || $item['quantity'] < 1) {
                throw new InvalidArgumentException('Invalid cart item.');
            }
            $total += $item['amount'] * $item['quantity'];
        }

        return $total;
    }
}
