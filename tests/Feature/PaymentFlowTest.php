<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\DepartmentPaymentProduct;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Payments\PagBankService;
use App\Services\Payments\PaymentFlowService;
use App\Services\Payments\PaymentProviderChargeException;
use App\Services\Payments\SalesMenuService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PaymentFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_pagbank_pix_creation_continues_when_qr_png_download_fails(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation(true);
        $department = $conversation->currentDepartment;
        $department->update([
            'payment_provider' => 'pagbank',
            'payment_settings' => array_merge($department->payment_settings ?? [], [
                'environment' => 'sandbox',
                'base_url' => 'https://sandbox.api.pagseguro.com',
                'api_key' => 'sandbox-token',
                'webhook_secret' => 'webhook-secret',
            ]),
        ]);

        Http::fake([
            'https://sandbox.api.pagseguro.com/orders' => Http::response([
                'id' => 'ORDE_TEST',
                'reference_id' => 'event-cart-5',
                'customer' => ['name' => 'Cliente'],
                'charges' => [[
                    'id' => 'CHAR_TEST',
                    'status' => 'WAITING',
                    'payment_method' => [
                        'type' => 'PIX',
                        'pix' => [
                            'expiration_date' => now()->addHour()->toIso8601String(),
                        ],
                    ],
                    'qr_code' => [
                        'id' => 'QRCO_TEST',
                        'text' => 'pix-copy-and-paste-code',
                    ],
                    'links' => [[
                        'rel' => 'QRCODE.PNG',
                        'href' => 'https://sandbox.api.pagseguro.com/qrcode/QRCO_TEST/png',
                    ]],
                ]],
            ], 201),
            'https://sandbox.api.pagseguro.com/qrcode/QRCO_TEST/png' => Http::response('unavailable', 500),
        ]);

        $response = app(PagBankService::class)->createPixCharge(
            $department->fresh(),
            $conversation,
            [
                'name' => 'Cliente Teste',
                'email' => 'cliente@example.test',
                'tax_id' => '52998224725',
                'cellphone' => '5517999999999',
            ],
            40000,
            'Evento de Teste - Ouro',
            'event-cart-5',
        );

        $this->assertSame('ORDE_TEST', $response['id']);
        $this->assertSame('pix-copy-and-paste-code', $response['local_pix_copy_paste']);
        $this->assertNull($response['local_qr_code_base64']);
        $homologation = $response['local_homologation'];
        Storage::disk('local')->assertExists($homologation['request_path']);
        Storage::disk('local')->assertExists($homologation['response_path']);
        $savedRequest = Storage::disk('local')->get($homologation['request_path']);
        $savedResponse = Storage::disk('local')->get($homologation['response_path']);
        $this->assertStringContainsString('Bearer [REMOVIDO]', $savedRequest);
        $this->assertStringContainsString('secret=[REMOVIDO]', $savedRequest);
        $this->assertStringNotContainsString('sandbox-token', $savedRequest);
        $this->assertStringNotContainsString('webhook-secret', $savedRequest);
        $this->assertStringContainsString('"http_status": 201', $savedResponse);
        $this->assertStringContainsString('ORDE_TEST', $savedResponse);
        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://sandbox.api.pagseguro.com/orders') {
                return false;
            }

            $payload = $request->data();

            return ($payload['charges'][0]['payment_method']['type'] ?? null) === 'PIX'
                && ($payload['charges'][0]['reference_id'] ?? null) === 'event-cart-5'
                && ! array_key_exists('qr_codes', $payload);
        });
    }

    public function test_admin_can_download_pagbank_homologation_request_and_response(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation(true);
        $requestPath = 'pagbank-homologation/org-'.$conversation->organization_id.'/department-'.$conversation->current_department_id.'/request.json';
        $responsePath = 'pagbank-homologation/org-'.$conversation->organization_id.'/department-'.$conversation->current_department_id.'/response.json';
        $paidWebhookRequestPath = 'pagbank-homologation/org-'.$conversation->organization_id.'/department-'.$conversation->current_department_id.'/paid-webhook-request.json';
        $paidWebhookResponsePath = 'pagbank-homologation/org-'.$conversation->organization_id.'/department-'.$conversation->current_department_id.'/paid-webhook-response.json';
        Storage::disk('local')->put($requestPath, '{"method":"POST"}');
        Storage::disk('local')->put($responsePath, '{"http_status":201}');
        Storage::disk('local')->put($paidWebhookRequestPath, '{"status":"PAID"}');
        Storage::disk('local')->put($paidWebhookResponsePath, '{"ok":true}');
        $payment = ConversationPayment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'provider' => 'pagbank',
            'status' => 'pending',
            'amount' => 10000,
            'currency' => 'BRL',
            'external_reference' => 'homologacao-1',
            'provider_payment_id' => 'ORDE_HOMOLOGATION',
            'provider_payload' => [
                'local_homologation' => [
                    'disk' => 'local',
                    'request_path' => $requestPath,
                    'response_path' => $responsePath,
                    'paid_webhook_request_path' => $paidWebhookRequestPath,
                    'paid_webhook_response_path' => $paidWebhookResponsePath,
                ],
            ],
        ]);
        $admin = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get(route('reports.index'))
            ->assertOk()
            ->assertSee('Homologação PagBank')
            ->assertSee('Criação request')
            ->assertSee('Criação response')
            ->assertSee('Webhook PAID request')
            ->assertSee('Webhook PAID response');
        $this->actingAs($admin)
            ->get(route('reports.payments.pagbank-homologation', [$payment, 'request']))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=pagbank-homologacao-1-request.json')
            ->assertStreamedContent('{"method":"POST"}');
        $this->actingAs($admin)
            ->get(route('reports.payments.pagbank-homologation', [$payment, 'response']))
            ->assertOk()
            ->assertStreamedContent('{"http_status":201}');
        $this->actingAs($admin)
            ->get(route('reports.payments.pagbank-homologation', [$payment, 'paid-webhook-request']))
            ->assertOk()
            ->assertStreamedContent('{"status":"PAID"}');
        $this->actingAs($admin)
            ->get(route('reports.payments.pagbank-homologation', [$payment, 'paid-webhook-response']))
            ->assertOk()
            ->assertStreamedContent('{"ok":true}');
    }

    public function test_pagbank_declined_pix_response_is_identified_for_conversation_recovery(): void
    {
        $conversation = $this->createConversation(true);
        $department = $conversation->currentDepartment;
        $department->update([
            'payment_provider' => 'pagbank',
            'payment_settings' => array_merge($department->payment_settings ?? [], [
                'environment' => 'sandbox',
                'base_url' => 'https://sandbox.api.pagseguro.com',
                'api_key' => 'sandbox-token',
            ]),
        ]);
        Http::fake([
            'https://sandbox.api.pagseguro.com/orders' => Http::response([
                'id' => 'ORDE_DECLINED',
                'reference_id' => 'event-cart-declined',
                'charges' => [[
                    'id' => 'CHAR_DECLINED',
                    'status' => 'DECLINED',
                    'payment_response' => ['message' => 'NAO AUTORIZADO PELO PAGSEGURO'],
                ]],
            ], 201),
        ]);

        try {
            app(PagBankService::class)->createPixCharge(
                $department->fresh(),
                $conversation,
                ['name' => 'Cliente', 'email' => 'cliente@example.test', 'tax_id' => '52998224725', 'cellphone' => '5517999999999'],
                40000,
                'Evento de teste',
                'event-cart-declined',
            );
            $this->fail('A resposta recusada deveria interromper a criacao do PIX.');
        } catch (PaymentProviderChargeException $exception) {
            $this->assertTrue($exception->isDeclined());
            $this->assertSame('DECLINED', $exception->body['charges'][0]['status'] ?? null);
        }
    }

    public function test_attendant_can_start_payment_flow_with_cobrar_command(): void
    {
        $conversation = $this->createConversation(true);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'payment-flow-start-1'],
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => '/cobrar',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent');

        $conversation->refresh();

        $this->assertTrue((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertSame('payer_name', $conversation->metadata['payment_flow_step'] ?? null);
        $this->assertSame('5511999999999', $conversation->metadata['payment_flow_data']['phone'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "Vamos gerar sua cobrança.\n\nInforme o nome completo do solicitante.",
            'status' => 'sent',
        ]);
    }

    public function test_attendant_can_restart_stale_payment_flow_with_cobrar_command(): void
    {
        $conversation = $this->createConversation(true);
        $conversation->forceFill([
            'metadata' => [
                'payment_flow_active' => true,
                'payment_flow_step' => 'review',
                'payment_flow_started_by_user_id' => 99,
                'payment_flow_started_at' => now()->subMinutes(10)->toIso8601String(),
                'payment_flow_department_id' => $conversation->current_department_id,
                'payment_flow_data' => [
                    'phone' => '5511999999999',
                    'payer_name' => 'Fluxo Antigo',
                    'email' => 'antigo@example.test',
                ],
            ],
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'payment-flow-restart-1'],
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => '/cobrar',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('feedback', 'Fluxo de cobranca reiniciado com sucesso.')
            ->assertJsonPath('message.status', 'sent');

        $conversation->refresh();

        $this->assertTrue((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertSame('payer_name', $conversation->metadata['payment_flow_step'] ?? null);
        $this->assertSame('5511999999999', $conversation->metadata['payment_flow_data']['phone'] ?? null);
        $this->assertSame([], $conversation->metadata['payment_flow_data']['cart_items'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "Vamos gerar sua cobrança.\n\nInforme o nome completo do solicitante.",
            'status' => 'sent',
        ]);
    }

    public function test_attendant_cannot_start_payment_flow_without_validated_provider(): void
    {
        $conversation = $this->createConversation(true, false, false, false);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => '/cobrar',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('feedback', 'Valide a comunicacao com o provider de pagamento antes de usar /cobrar.');
    }

    public function test_attendant_cannot_start_payment_flow_for_conversation_created_before_payment_enablement(): void
    {
        $conversation = $this->createConversation(true);
        $conversation->forceFill([
            'created_at' => now()->subDays(2),
        ])->save();
        $conversation->currentDepartment->forceFill([
            'payment_settings' => array_merge($conversation->currentDepartment->payment_settings ?? [], [
                'enabled_at' => now()->subDay()->toIso8601String(),
            ]),
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => '/cobrar',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('feedback', 'A cobranca deste departamento esta disponivel apenas para atendimentos iniciados apos a habilitacao.');
    }

    public function test_payment_flow_can_collect_data_and_create_pix_charge(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation(true);
        $flowService = app(PaymentFlowService::class);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $textMessageCounter = 0;
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => function () use (&$textMessageCounter) {
                $textMessageCounter++;

                return Http::response([
                    'key' => ['id' => 'payment-flow-msg-'.$textMessageCounter],
                ], 200);
            },
            'https://api.abacatepay.com/v2/transparents/create' => Http::response([
                'data' => [
                    'id' => 'pix_char_abc123',
                    'status' => 'PENDING',
                    'brCode' => '000201PIXTESTE123',
                    'brCodeBase64' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nPIX"),
                    'expiresAt' => now()->addHour()->toIso8601String(),
                    'customer' => ['id' => 'cust_123'],
                ],
                'success' => ['message' => 'Checkout transparente criado com sucesso'],
                'error' => null,
            ], 200),
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => ['id' => 'payment-flow-media-1'],
            ], 200),
        ]);

        $flowService->startFlow($conversation, $user);

        foreach ([
            'Maria da Silva',
            'SIM',
            'Ana Clara',
            '2A',
            'maria@example.test',
            '52998224725',
            'CONFIRMAR',
        ] as $body) {
            $message = ConversationMessage::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'contact_phone' => $conversation->contact->phone,
                'message_type' => 'text',
                'body' => $body,
                'status' => 'received',
                'received_at' => now(),
            ]);

            $flowService->handleIncomingMessage($conversation->fresh(), $message);
        }

        $conversation->refresh();
        $payment = $conversation->payments()->first();

        $this->assertNotNull($payment);
        $this->assertSame('pending', $payment->status);
        $this->assertSame('000201PIXTESTE123', $payment->pix_copy_paste);
        $this->assertSame('pix_char_abc123', $payment->provider_payment_id);
        $this->assertSame('Maria da Silva', $payment->payer_snapshot['payer_name'] ?? null);
        $this->assertSame('Ana Clara', $payment->payer_snapshot['student_name'] ?? null);
        $this->assertSame('2A', $payment->payer_snapshot['student_classroom'] ?? null);
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertDatabaseHas('contacts', [
            'id' => $conversation->contact_id,
            'name' => 'Maria da Silva',
            'email' => 'maria@example.test',
            'document' => '529.982.247-25',
            'student_name' => 'Ana Clara',
        ]);
        Storage::disk('local')->assertExists((string) $payment->qr_code_storage_path);
    }

    public function test_payment_flow_can_build_cart_and_reuse_customer_data(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation(true, true, true);
        $flowService = app(PaymentFlowService::class);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $textMessageCounter = 0;
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => function () use (&$textMessageCounter) {
                $textMessageCounter++;

                return Http::response([
                    'key' => ['id' => 'payment-flow-cart-msg-'.$textMessageCounter],
                ], 200);
            },
            'https://api.abacatepay.com/v2/transparents/create' => Http::response([
                'data' => [
                    'id' => 'pix_cart_123',
                    'status' => 'PENDING',
                    'brCode' => '000201PIXCARRINHO123',
                    'brCodeBase64' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nPIX"),
                    'expiresAt' => now()->addHour()->toIso8601String(),
                    'customer' => ['id' => 'cust_cart_123'],
                ],
                'success' => ['message' => 'Checkout transparente criado com sucesso'],
                'error' => null,
            ], 200),
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => ['id' => 'payment-flow-cart-media'],
            ], 200),
        ]);

        $flowService->startFlow($conversation, $user);

        foreach ([
            '1',
            '2',
            'MAIS',
            '2',
            '1',
            'FINALIZAR',
            'SIM',
            'CONFIRMAR',
        ] as $body) {
            $message = ConversationMessage::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'contact_phone' => $conversation->contact->phone,
                'message_type' => 'text',
                'body' => $body,
                'status' => 'received',
                'received_at' => now(),
            ]);

            $flowService->handleIncomingMessage($conversation->fresh(), $message);
        }

        $payment = $conversation->fresh()->payments()->first();

        $this->assertNotNull($payment);
        $this->assertSame(35000, $payment->amount);
        $this->assertSame('Carrinho com 3 item(ns)', $payment->product_name);
        $this->assertCount(2, $payment->items_snapshot ?? []);
        $this->assertSame('Maria da Silva', $payment->payer_snapshot['payer_name'] ?? null);
        $this->assertSame('Ana Clara', $payment->payer_snapshot['student_name'] ?? null);
        $this->assertSame('2A', $payment->payer_snapshot['student_classroom'] ?? null);
        $this->assertSame('maria@example.test', $payment->payer_snapshot['email'] ?? null);
    }

    public function test_payment_flow_retries_charge_creation_automatically_after_generic_provider_failure(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation(true);
        $flowService = app(PaymentFlowService::class);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $textMessageCounter = 0;
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => function () use (&$textMessageCounter) {
                $textMessageCounter++;

                return Http::response([
                    'key' => ['id' => 'payment-flow-retry-msg-'.$textMessageCounter],
                ], 200);
            },
            'https://api.abacatepay.com/v2/transparents/create' => Http::sequence()
                ->push(['success' => false, 'data' => null], 500)
                ->push([
                    'data' => [
                        'id' => 'pix_retry_123',
                        'status' => 'PENDING',
                        'brCode' => '000201PIXRETRY123',
                        'brCodeBase64' => 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nPIX"),
                        'expiresAt' => now()->addHour()->toIso8601String(),
                        'customer' => ['id' => 'cust_retry_123'],
                    ],
                ], 200),
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => ['id' => 'payment-flow-retry-media-1'],
            ], 200),
        ]);

        $flowService->startFlow($conversation, $user);

        foreach ([
            'Maria da Silva',
            'SIM',
            'Ana Clara',
            '2A',
            'maria@example.test',
            '52998224725',
            'CONFIRMAR',
        ] as $body) {
            $message = ConversationMessage::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'contact_phone' => $conversation->contact->phone,
                'message_type' => 'text',
                'body' => $body,
                'status' => 'received',
                'received_at' => now(),
            ]);

            $flowService->handleIncomingMessage($conversation->fresh(), $message);
        }

        $conversation->refresh();
        $payment = $conversation->payments()->first();

        $this->assertNotNull($payment);
        $this->assertSame('pix_retry_123', $payment->provider_payment_id);
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
    }

    public function test_payment_flow_returns_to_cpf_step_when_provider_rejects_customer_tax_id(): void
    {
        $conversation = $this->createConversation(true);
        $flowService = app(PaymentFlowService::class);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Financeiro Evento',
        ]);

        $textMessageCounter = 0;
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => function () use (&$textMessageCounter) {
                $textMessageCounter++;

                return Http::response([
                    'key' => ['id' => 'payment-flow-failed-msg-'.$textMessageCounter],
                ], 200);
            },
            'https://api.abacatepay.com/v2/transparents/create' => Http::response([
                'success' => false,
                'data' => null,
                'error' => [
                    'message' => 'Customer taxId is invalid.',
                ],
            ], 422),
        ]);

        $flowService->startFlow($conversation, $user);

        foreach ([
            'Maria da Silva',
            'SIM',
            'Ana Clara',
            '2A',
            'maria@example.test',
            '52998224725',
            'CONFIRMAR',
        ] as $body) {
            $message = ConversationMessage::query()->create([
                'organization_id' => $conversation->organization_id,
                'conversation_id' => $conversation->id,
                'department_id' => $conversation->current_department_id,
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'contact_phone' => $conversation->contact->phone,
                'message_type' => 'text',
                'body' => $body,
                'status' => 'received',
                'received_at' => now(),
            ]);

            $flowService->handleIncomingMessage($conversation->fresh(), $message);
        }

        $conversation->refresh();

        $this->assertTrue((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertSame('cpf', $conversation->metadata['payment_flow_step'] ?? null);
        $this->assertSame(
            'Nao foi possivel criar a cobranca PIX no provider. Detalhe do provider: Customer taxId is invalid.',
            $conversation->metadata['payment_flow_last_error']['message'] ?? null
        );
        $this->assertSame('cpf', $conversation->metadata['payment_flow_last_error']['field'] ?? null);
        $this->assertDatabaseMissing('conversation_payments', [
            'conversation_id' => $conversation->id,
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => 'O provider recusou o CPF do solicitante. Informe novamente o CPF.',
            'status' => 'sent',
        ]);
    }

    public function test_paid_payment_sends_receipt_document_in_conversation(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation(true);
        $flowService = app(PaymentFlowService::class);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'payment-confirmed-1'],
            ], 200),
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => ['id' => 'payment-receipt-1'],
            ], 200),
        ]);

        $payment = $conversation->payments()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'provider' => 'abacatepay',
            'status' => 'pending',
            'amount' => 15000,
            'currency' => 'BRL',
            'product_name' => 'Inscricao evento ETEC',
            'unit_amount' => 15000,
            'quantity' => 1,
            'provider_payment_id' => 'pix_paid_123',
            'external_reference' => 'conv-1-paid-123',
            'description' => 'Inscricao evento ETEC',
            'payer_snapshot' => [
                'payer_name' => 'Maria da Silva',
                'email' => 'maria@example.test',
                'cpf' => '52998224725',
                'phone' => '5511999999999',
            ],
            'provider_payload' => [],
        ]);

        $flowService->markPaymentAsPaid($payment->fresh(), [
            'event' => 'transparent.completed',
        ]);

        $payment->refresh();

        $this->assertSame('paid', $payment->status);
        $this->assertNotNull($payment->paid_at);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'message_type' => 'text',
            'body' => 'Pagamento confirmado com sucesso. Obrigado!',
            'status' => 'sent',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'message_type' => 'document',
            'body' => 'Comprovante de pagamento',
            'status' => 'sent',
        ]);

        $receiptMessage = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('message_type', 'document')
            ->latest('id')
            ->firstOrFail();

        $attachment = $receiptMessage->attachments()->firstOrFail();

        $this->assertSame('application/pdf', $attachment->mime_type);
        $this->assertSame('Comprovante de Pagamento.pdf', $attachment->display_name);
        Storage::disk('local')->assertExists($attachment->storage_path);
    }

    public function test_sales_menu_can_prompt_and_show_products_without_starting_charge_flow(): void
    {
        $conversation = $this->createConversation(true, true, false);
        $conversation->currentDepartment->forceFill([
            'payment_settings' => array_merge($conversation->currentDepartment->payment_settings ?? [], [
                'initial_message' => 'Bem-vindo ao setor do evento. Confira os produtos abaixo.',
            ]),
        ])->save();
        $salesMenuService = app(SalesMenuService::class);

        $textMessageCounter = 0;
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => function () use (&$textMessageCounter) {
                $textMessageCounter++;

                return Http::response([
                    'key' => ['id' => 'sales-menu-msg-'.$textMessageCounter],
                ], 200);
            },
        ]);

        $this->assertTrue($salesMenuService->promptMenuIfEligible($conversation, null, true));

        $conversation->refresh();
        $this->assertTrue((bool) ($conversation->metadata['awaiting_sales_menu_choice'] ?? false));

        $choiceMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => '1',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->assertTrue($salesMenuService->handleIncomingMessage($conversation->fresh(), $choiceMessage));

        $conversation->refresh();
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['awaiting_sales_menu_choice'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['sales_menu_handoff_to_human'] ?? false));
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "Produtos disponiveis:\n\n1. Camiseta do Evento - R$ 150,00 | Camiseta oficial\n2. Ingresso - R$ 50,00 | Entrada para o evento\n\nSe quiser seguir com a compra, um atendente ira continuar o atendimento e gerar o PIX por aqui.",
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "Bem-vindo ao setor do evento. Confira os produtos abaixo.\n\nOla! Escolha uma opcao:\n\n1. Ver produtos\n2. Falar com atendente\n3. Ver status do pedido\n\nProdutos em destaque:\n- Camiseta do Evento - R$ 150,00\n- Ingresso - R$ 50,00\n\nResponda com o numero da opcao desejada.",
        ]);
    }

    public function test_sales_menu_is_not_prompted_without_validated_provider(): void
    {
        $conversation = $this->createConversation(true, true, false, false);
        $salesMenuService = app(SalesMenuService::class);

        $this->assertFalse($salesMenuService->promptMenuIfEligible($conversation, null, true));
        $this->assertFalse($salesMenuService->departmentSupportsMenu($conversation->currentDepartment));
    }

    public function test_closing_conversation_clears_payment_flow_and_sales_menu_state(): void
    {
        $conversation = $this->createConversation(true, true);
        $conversation->forceFill([
            'metadata' => [
                'payment_flow_active' => true,
                'payment_flow_step' => 'payer_name',
                'payment_flow_started_by_user_id' => 99,
                'payment_flow_started_at' => now()->subMinute()->toIso8601String(),
                'payment_flow_department_id' => $conversation->current_department_id,
                'payment_flow_data' => ['phone' => '5511999999999'],
                'awaiting_sales_menu_choice' => true,
                'sales_menu_prompted_at' => now()->subMinute()->toIso8601String(),
                'sales_menu_handoff_to_human' => true,
            ],
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'conversation-close-1'],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/close")
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertNull($conversation->metadata['payment_flow_step'] ?? null);
        $this->assertNull($conversation->metadata['payment_flow_data'] ?? null);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_sales_menu_choice'] ?? false));
        $this->assertNull($conversation->metadata['sales_menu_prompted_at'] ?? null);
        $this->assertNull($conversation->metadata['sales_menu_handoff_to_human'] ?? null);
    }

    private function createConversation(
        bool $withPayment,
        bool $withProducts = false,
        bool $withSavedContact = false,
        bool $withValidatedPaymentProvider = true
    ): Conversation {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Evento',
            'slug' => 'evento',
            'is_default' => true,
            'is_active' => true,
            'payment_enabled' => $withPayment,
            'payment_provider' => $withPayment ? 'abacatepay' : null,
            'payment_settings' => $withPayment ? [
                'base_url' => 'https://api.abacatepay.com/v2',
                'api_key' => 'abacate-secret',
                'webhook_secret' => 'webhook-secret',
                'expires_in' => 3600,
                'default_amount' => 15000,
                'default_description' => 'Inscricao evento ETEC',
                'enabled_at' => now()->subMinute()->toIso8601String(),
                'last_test_status' => $withValidatedPaymentProvider ? 'success' : null,
                'validated_at' => $withValidatedPaymentProvider ? now()->subMinute()->toIso8601String() : null,
            ] : null,
            'sort_order' => 1,
        ]);

        foreach (range(0, 6) as $day) {
            DepartmentBusinessHour::query()->create([
                'organization_id' => $organization->id,
                'department_id' => $department->id,
                'day_of_week' => $day,
                'opens_at' => in_array($day, [0, 6], true) ? null : '08:00',
                'closes_at' => in_array($day, [0, 6], true) ? null : '18:00',
                'is_closed' => in_array($day, [0, 6], true),
            ]);
        }

        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Escola Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'school-main',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => $withSavedContact ? 'Maria da Silva' : 'Maria Silva',
            'phone' => '5511999999999',
            'email' => $withSavedContact ? 'maria@example.test' : null,
            'document' => $withSavedContact ? '529.982.247-25' : null,
            'contact_type' => 'parent',
            'metadata' => $withSavedContact ? [
                'payment_student_classroom' => '2A',
                'payment_related_to_student' => true,
            ] : null,
        ]);
        if ($withSavedContact) {
            // Frozen school-module compatibility field is intentionally outside Contact fillable data.
            $contact->forceFill(['student_name' => 'Ana Clara'])->saveQuietly();
        }

        if ($withProducts) {
            DepartmentPaymentProduct::query()->create([
                'organization_id' => $organization->id,
                'department_id' => $department->id,
                'name' => 'Camiseta do Evento',
                'description' => 'Camiseta oficial',
                'amount' => 15000,
                'requires_student_context' => true,
                'is_active' => true,
                'sort_order' => 1,
            ]);

            DepartmentPaymentProduct::query()->create([
                'organization_id' => $organization->id,
                'department_id' => $department->id,
                'name' => 'Ingresso',
                'description' => 'Entrada para o evento',
                'amount' => 5000,
                'requires_student_context' => false,
                'is_active' => true,
                'sort_order' => 2,
            ]);
        }

        return Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Oi',
            'last_message_at' => now(),
            'unread_count' => 1,
        ]);
    }
}
