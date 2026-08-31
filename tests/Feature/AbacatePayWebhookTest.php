<?php

namespace Tests\Feature;

use App\Services\Payments\AbacatePayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbacatePayWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_accepts_json_body_sent_as_plain_text(): void
    {
        $payload = [
            'event' => 'transparent.completed',
            'apiVersion' => 2,
            'devMode' => true,
            'data' => [
                'transparent' => [
                    'id' => 'pix_char_unknown',
                    'externalId' => null,
                    'status' => 'PAID',
                    'metadata' => [
                        'externalReference' => 'event-cart-1',
                    ],
                ],
            ],
        ];
        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $publicKey = (new \ReflectionClass(AbacatePayService::class))
            ->getReflectionConstant('HMAC_PUBLIC_KEY')
            ->getValue();
        $signature = base64_encode(hash_hmac('sha256', $rawBody, $publicKey, true));

        $this->call(
            'POST',
            '/webhooks/abacatepay?webhookSecret=test-secret',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'text/plain',
                'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
            ],
            $rawBody,
        )->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'payment_not_found',
        ]);
    }
}
