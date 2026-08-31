<?php

namespace Tests\Feature;

use App\Services\Payments\AbacatePayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbacatePayWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_signature_verification_accepts_provider_header_formats(): void
    {
        $rawBody = '{"type":"transparent.completed"}';
        $publicKey = (new \ReflectionClass(AbacatePayService::class))
            ->getReflectionConstant('HMAC_PUBLIC_KEY')
            ->getValue();
        $binaryHmac = hash_hmac('sha256', $rawBody, $publicKey, true);
        $service = app(AbacatePayService::class);

        $this->assertTrue($service->verifyWebhookSignature($rawBody, base64_encode($binaryHmac)));
        $this->assertTrue($service->verifyWebhookSignature($rawBody, 'sha256='.base64_encode($binaryHmac)));
        $this->assertTrue($service->verifyWebhookSignature($rawBody, bin2hex($binaryHmac)));
        $this->assertFalse($service->verifyWebhookSignature($rawBody, 'invalid-signature'));
    }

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

    public function test_webhook_accepts_v2_type_field_instead_of_event(): void
    {
        $payload = [
            'type' => 'transparent.completed',
            'timestamp' => '2026-08-31T00:06:16.640Z',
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

        $this->postJson('/webhooks/abacatepay', $payload)
            ->assertOk()
            ->assertJson([
                'success' => true,
                'ignored' => true,
                'reason' => 'payment_not_found',
            ]);
    }

    public function test_webhook_accepts_html_entity_encoded_json_in_payload_field(): void
    {
        $rawBody = json_encode([
            'event' => 'transparent.completed',
            'data' => [
                'transparent' => [
                    'id' => 'pix_char_unknown',
                    'metadata' => ['externalReference' => 'event-cart-1'],
                ],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $this->post('/webhooks/abacatepay', [
            'payload' => htmlentities($rawBody, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ])->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'payment_not_found',
        ]);
    }

    public function test_invalid_payload_returns_diagnostic_reason(): void
    {
        $this->call(
            'POST',
            '/webhooks/abacatepay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            'invalid payload',
        )->assertStatus(422)->assertJson([
            'success' => false,
            'reason' => 'payload_format_unrecognized',
        ]);
    }

    public function test_webhook_route_accepts_secret_as_path_segment(): void
    {
        $this->call(
            'POST',
            '/webhooks/abacatepay/abcdefghijklmnopqrstuvwxyzABCDEF',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            'invalid payload',
        )->assertStatus(422)->assertJson([
            'success' => false,
            'reason' => 'payload_format_unrecognized',
        ]);
    }

    public function test_webhook_accepts_non_standard_markdown_escapes_from_provider_replay(): void
    {
        $payload = [
            'event' => 'transparent.completed',
            'data' => [
                'transparent' => [
                    'id' => 'pix_char_unknown',
                    'frequency' => 'ONE_TIME',
                    'metadata' => ['externalReference' => 'event-cart-1'],
                ],
            ],
        ];
        $rawBody = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $escapedBody = str_replace('_', '\\_', $rawBody);

        $this->call(
            'POST',
            '/webhooks/abacatepay',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $escapedBody,
        )->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'payment_not_found',
        ]);
    }
}
