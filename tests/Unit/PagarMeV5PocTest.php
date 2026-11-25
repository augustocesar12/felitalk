<?php

namespace Tests\Unit;

use App\Services\Payments\PagarMeV5Poc;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PagarMeV5PocTest extends TestCase
{
    private array $items = [['name' => 'Servico', 'amount' => 2500, 'quantity' => 2]];

    public function test_pix_contract_and_response_identifiers(): void
    {
        $poc = new PagarMeV5Poc;
        $request = $poc->pixOrder('org1-sale42', $this->items, [
            'name' => 'Cliente Teste', 'email' => 'cliente@example.test', 'document' => '00000000000',
            'phones' => ['mobile_phone' => ['country_code' => '55', 'area_code' => '11', 'number' => '999999999']],
        ], 1800);
        $this->assertSame('org1-sale42', $request['code']);
        $this->assertSame(1800, $request['payments'][0]['pix']['expires_in']);
        $this->assertSame(2500, $request['items'][0]['amount']);
        $response = $poc->pixResponse([
            'id' => 'or_mock', 'code' => 'org1-sale42', 'status' => 'pending',
            'charges' => [['id' => 'ch_mock', 'status' => 'pending', 'last_transaction' => [
                'id' => 'tran_mock', 'qr_code' => 'PIX-SINTETICO',
                'qr_code_url' => 'https://example.test/qr.png', 'expires_at' => '2026-11-24T15:00:00Z',
            ]]],
        ]);
        $this->assertSame('ch_mock', $response['charge_id']);
        $this->assertSame('PIX-SINTETICO', $response['pix_copy_paste']);
    }

    public function test_card_link_is_single_paid_session_credit_only_and_uses_cart_total(): void
    {
        $poc = new PagarMeV5Poc;
        $request = $poc->cardLink('org1-sale42', $this->items, 60, 3);
        $this->assertSame(1, $request['max_paid_sessions']);
        $this->assertSame(['credit_card'], $request['payment_settings']['accepted_payment_methods']);
        $this->assertSame('auth_and_capture', $request['payment_settings']['credit_card_settings']['operation_type']);
        $this->assertSame([1, 2, 3], array_column($request['payment_settings']['credit_card_settings']['installments'], 'number'));
        $this->assertSame([5000, 5000, 5000], array_column($request['payment_settings']['credit_card_settings']['installments'], 'total'));
        $this->assertSame(2, $request['cart_settings']['items'][0]['default_quantity']);
        $this->assertSame('pl_mock', $poc->linkResponse([
            'id' => 'pl_mock', 'order_code' => 'org1-sale42', 'url' => 'https://example.test/checkout',
        ], 'org1-sale42')['link_id']);
        $this->assertSame('org1-sale42', $poc->linkResponse([
            'id' => 'pl_mock', 'url' => 'https://example.test/checkout',
        ], 'org1-sale42')['order_code']);
    }

    public function test_rejects_bad_money_and_unrelated_link(): void
    {
        $poc = new PagarMeV5Poc;
        try {
            $poc->cardLink('org1-sale42', [['name' => 'Servico', 'amount' => 25.00, 'quantity' => 1]], 60, 1);
            $this->fail('Float amount accepted.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $this->expectException(InvalidArgumentException::class);
        $poc->linkResponse(['id' => 'pl_mock', 'order_code' => 'another-sale', 'url' => 'https://example.test'], 'org1-sale42');
    }
}
