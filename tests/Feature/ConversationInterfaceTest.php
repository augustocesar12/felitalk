<?php

namespace Tests\Feature;

use App\Http\Controllers\ConversationAttachmentController;
use App\Jobs\CaptureInboundConversationAttachment;
use App\Jobs\ProcessConversationAttachmentOcr;
use App\Jobs\ProcessConversationAudioTranscription;
use App\Jobs\ProcessConversationSaleAnalysis;
use App\Jobs\RetryWhatsappOutboundMessage;
use App\Legacy\School\SchoolContactCompatibility;
use App\Models\ApiUsageLog;
use App\Models\Classroom;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentOcrResult;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\MessageTemplate;
use App\Models\Organization;
use App\Models\OrganizationLicense;
use App\Models\OrganizationStorageUsage;
use App\Models\Student;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\AI\ConversationAttachmentOcrService;
use App\Services\AI\ConversationAudioTranscriptionService;
use App\Services\AI\ConversationSaleContextAiService;
use App\Services\Conversations\ConversationSaleItemExtractor;
use App\Services\Storage\AttachmentStorageService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\ConversationService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class ConversationInterfaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_conversation_index_renders(): void
    {
        $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => Organization::query()->first()->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Central de Atendimento')
            ->assertSee('Meus atendimentos')
            ->assertSee('Interno portal')
            ->assertSee('Sem responsavel')
            ->assertSee('Maria Silva');
    }

    public function test_conversation_index_searches_exact_hash_id(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/conversations?search=%23'.$conversation->id)
            ->assertOk()
            ->assertViewHas('conversations', fn ($results) => $results->pluck('id')->all() === [$conversation->id]);

        $this->get('/conversations?search=%23'.($conversation->id + 10000))
            ->assertOk()
            ->assertViewHas('conversations', fn ($results) => $results->isEmpty());
    }

    public function test_new_conversation_contact_list_is_not_limited_and_shows_linked_students(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $now = now();
        Contact::query()->insert(collect(range(1, 500))->map(fn (int $index) => [
            'organization_id' => $conversation->organization_id,
            'name' => sprintf('Contato %03d', $index),
            'phone' => '5511'.str_pad((string) $index, 9, '0', STR_PAD_LEFT),
            'contact_type' => 'parent',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all());

        $lastContact = Contact::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Zulmira Responsavel',
            'phone' => '5511999990000',
            'contact_type' => 'parent',
        ]);
        $student = Student::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Aluno Vinculado',
            'contact_type' => 'student',
            'is_active' => true,
        ]);
        DB::table('contact_student')->insert([
            'contact_id' => $lastContact->id,
            'student_id' => $student->id,
            'organization_id' => $conversation->organization_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Zulmira Responsavel - 5511999990000 - Aluno(s): Aluno Vinculado');
    }

    public function test_admin_can_search_conversations_by_message_context(): void
    {
        $conversation = $this->createConversation();
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Segue a chave pix para pagamento manual.',
            'status' => 'sent_simulated',
            'sent_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=pix')
            ->assertOk()
            ->assertSee('Busca por Contexto')
            ->assertSee('Maria Silva')
            ->assertSee('Mensagem')
            ->assertSee('Segue a chave pix');
    }

    public function test_non_admin_cannot_access_context_search(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search')
            ->assertForbidden();
    }

    public function test_admin_can_export_complete_context_search_as_xls(): void
    {
        $conversation = $this->createConversation();
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa para o juninao',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search/export/xls?context=juninao')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.ms-excel; charset=UTF-8')
            ->assertSee('Exportacao completa da busca por contexto')
            ->assertSee('Maria Silva')
            ->assertSee('Total de conversas');
    }

    public function test_sale_analysis_batch_status_requires_new_generation_after_start_time(): void
    {
        Queue::fake();
        config()->set('services.openai.sales_analysis_enabled', true);
        config()->set('services.openai.api_key', 'test-key');
        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'ai_summary');
        $conversation->forceFill([
            'metadata' => [
                'sale_ai_analysis' => [
                    'items' => ['mesa' => 1],
                    'summary' => '1 Mesa',
                    'evidence' => ['Vou querer uma mesa'],
                    'purchases' => [[
                        'label' => 'Compra 1',
                        'items' => ['mesa' => 1],
                        'summary' => '1 Mesa',
                        'evidence' => ['Vou querer uma mesa'],
                        'status' => 'confirmed',
                    ]],
                    'last_message_id' => 999999,
                    'latest_ocr_result_id' => 0,
                    'generated_at' => now()->subHour()->toIso8601String(),
                ],
            ],
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $startResponse = $this->actingAs($user)
            ->postJson(route('admin.conversation-context-search.sale-analysis-batches.store'), [
                'limit' => 10,
                'force' => true,
                'filters' => [],
            ])
            ->assertOk();

        $batchKey = $startResponse->json('batch_key');

        $this->actingAs($user)
            ->getJson(route('admin.conversation-context-search.sale-analysis-batches.show', ['batchKey' => $batchKey]))
            ->assertOk()
            ->assertJsonPath('finished', false);
    }

    public function test_context_search_finds_completed_ocr_pix_receipts(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => null,
            'media_mime_type' => 'image/png',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/pix.png',
            'stored_name' => 'pix.png',
            'display_name' => 'Comprovante Pix.png',
            'original_name' => 'Comprovante Pix.png',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix recebido no valor de R$ 150,00.',
            'searchable_text' => 'comprovante pix recebido valor 150 transacao abc123',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '150.00',
                'transaction_id' => 'abc123',
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=abc123&pix_receipt=1')
            ->assertOk()
            ->assertSee('Maria Silva')
            ->assertSee('OCR do anexo')
            ->assertSee('Comprovante Pix recebido');
    }

    public function test_sale_context_ai_service_analyzes_full_sale_conversation_and_caches_result(): void
    {
        config()->set('services.openai.sales_analysis_enabled', true);
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.sales_analysis_model', 'gpt-5-nano');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'ai_summary');
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa e depois mais uma cadeira.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/sale-ai.png',
            'stored_name' => 'sale-ai.png',
            'display_name' => 'Sale AI.png',
            'original_name' => 'Sale AI.png',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 80,00',
            'searchable_text' => 'comprovante pix r$ 80,00',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '80.00',
            ],
            'processed_at' => now(),
        ]);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_sale_ctx_001',
                'model' => 'gpt-5-nano',
                'usage' => [
                    'input_tokens' => 120,
                    'output_tokens' => 40,
                    'total_tokens' => 160,
                ],
                'output_text' => '{"items":{"mesa":1,"cadeira":1,"bingao":0},"summary":"1 Mesa, 1 Cadeira","evidence":["Vou querer uma mesa","mais uma cadeira"],"confidence":0.96}',
            ], 200),
        ]);

        $result = app(ConversationSaleContextAiService::class)->analyzeAndStore($conversation->fresh([
            'contact',
            'currentDepartment',
            'messages.senderUser',
            'messages.attachments.ocrResult',
            'attachments.ocrResult',
        ]), true);

        $this->assertSame(['mesa' => 1, 'cadeira' => 1], $result['items']);
        $this->assertSame('1 Mesa, 1 Cadeira', $result['summary']);
        $this->assertSame('ai', $result['source']);

        $conversation->refresh();

        $this->assertSame(
            ['mesa' => 1, 'cadeira' => 1],
            $conversation->metadata['sale_ai_analysis']['items'] ?? null
        );
        $this->assertSame('sale_context_analysis', ApiUsageLog::query()->latest('id')->value('feature'));
    }

    public function test_sale_context_ai_service_sends_sanitized_attendant_menu_and_requires_confirmation_context(): void
    {
        config()->set('services.openai.sales_analysis_enabled', true);
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.sales_analysis_model', 'gpt-5-nano');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'ai_summary');

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => "*Secretaria* - Informacoes sobre o Juninao:\nMesa com 4 lugares R\$60,00\nate 2 adicionais de cadeira por mesa no valor de R\$20,00 cada cadeira\n\n*BINGAO R\$20,00*\nPix para o CNPJ da APM da Etec de Olimpia\n14.858.360/0001-33\nTeremos praca de alimentacao com salgados, doces e bebidas.\nOs alunos nao pagam para entrar no evento.",
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(5),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa.',
            'status' => 'received',
            'received_at' => now()->subMinutes(4),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Sua mesa e a numero 126. Obrigado pela aquisicao!',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(3),
        ]);

        Http::fake([
            'https://api.openai.com/v1/responses' => function ($request) {
                $payload = $request->data();
                $systemText = $payload['input'][0]['content'][0]['text'] ?? '';
                $userText = $payload['input'][1]['content'][0]['text'] ?? '';

                $this->assertStringContainsString('Nao considere compra concluida apenas por intencao do cliente', $systemText);
                $this->assertStringContainsString('Mesa com 4 lugares', $userText);
                $this->assertStringContainsString('cadeira por mesa', $userText);
                $this->assertStringContainsString('BINGAO', $userText);
                $this->assertStringContainsString('14.858.360/0001-33', $userText);
                $this->assertStringContainsString('Sua mesa e a numero 126. Obrigado pela aquisicao!', $userText);
                $this->assertStringNotContainsString('praca de alimentacao', $userText);
                $this->assertStringNotContainsString('alunos nao pagam', $userText);

                return Http::response([
                    'id' => 'resp_sale_ctx_002',
                    'model' => 'gpt-5-nano',
                    'usage' => [
                        'input_tokens' => 100,
                        'output_tokens' => 30,
                        'total_tokens' => 130,
                    ],
                    'output_text' => '{"items":{"mesa":1,"cadeira":0,"bingao":0},"summary":"1 Mesa","evidence":["Sua mesa e a numero 126"],"confidence":0.95}',
                ], 200);
            },
        ]);

        $result = app(ConversationSaleContextAiService::class)->analyzeAndStore($conversation->fresh([
            'contact',
            'currentDepartment',
            'messages.senderUser',
            'messages.attachments.ocrResult',
            'attachments.ocrResult',
        ]), true);

        $this->assertSame(['mesa' => 1], $result['items']);
    }

    public function test_sale_context_ai_service_falls_back_to_confirmed_rule_summary_when_ai_misses_plural_table_confirmation(): void
    {
        config()->set('services.openai.sales_analysis_enabled', true);
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.sales_analysis_model', 'gpt-5-nano');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'ai_summary');

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Gostaria de comprar mesa para a festa de amanha, duas mesas.',
            'status' => 'received',
            'received_at' => now()->subMinutes(8),
        ]);
        $paymentMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => '[Imagem] comprovante pix',
            'status' => 'received',
            'received_at' => now()->subMinutes(7),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/jpeg',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/fran-duas-mesas.jpg',
            'stored_name' => 'fran-duas-mesas.jpg',
            'display_name' => 'fran-duas-mesas.jpg',
            'original_name' => 'fran-duas-mesas.jpg',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 120,00',
            'searchable_text' => 'comprovante pix r$ 120,00',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '120.00',
            ],
            'processed_at' => now()->subMinutes(7),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Suas mesas sao 120 e 121',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(6),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Vao estar no seu nome ok',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(5),
        ]);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_sale_ctx_003',
                'model' => 'gpt-5-nano',
                'usage' => [
                    'input_tokens' => 120,
                    'output_tokens' => 40,
                    'total_tokens' => 160,
                ],
                'output_text' => '{"items":{},"summary":"Nao houve confirmacao suficiente.","evidence":["pagamento via pix"],"confidence":0.52}',
            ], 200),
        ]);

        $result = app(ConversationSaleContextAiService::class)->analyzeAndStore($conversation->fresh([
            'contact',
            'currentDepartment',
            'messages.senderUser',
            'messages.attachments.ocrResult',
            'attachments.ocrResult',
        ]), true);

        $this->assertSame(['mesa' => 2], $result['items']);
        $this->assertSame('2 Mesas', $result['summary']);
    }

    public function test_sale_item_extractor_detects_plural_table_confirmation_with_receipt(): void
    {
        $conversation = $this->createConversation();

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Gostaria de comprar mesa para a festa de amanha, duas mesas.',
            'status' => 'received',
            'received_at' => now()->subMinutes(8),
        ]);
        $paymentMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => '[Imagem] comprovante pix',
            'status' => 'received',
            'received_at' => now()->subMinutes(7),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/jpeg',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/fran-duas-mesas-extractor.jpg',
            'stored_name' => 'fran-duas-mesas-extractor.jpg',
            'display_name' => 'fran-duas-mesas-extractor.jpg',
            'original_name' => 'fran-duas-mesas-extractor.jpg',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 120,00',
            'searchable_text' => 'comprovante pix r$ 120,00',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '120.00',
            ],
            'processed_at' => now()->subMinutes(7),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Suas mesas sao 120 e 121',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(6),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Vao estar no seu nome ok',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(5),
        ]);

        $summary = app(ConversationSaleItemExtractor::class)->extractFromConversation($conversation);

        $this->assertSame(['mesa' => 2], $summary['items']);
        $this->assertSame('2 Mesas', $summary['summary']);
    }

    public function test_context_search_prefers_cached_sale_ai_analysis_when_available(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Contexto espalhado de venda.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $conversation->forceFill([
            'metadata' => array_merge($conversation->metadata ?? [], [
                'sale_ai_analysis' => [
                    'items' => ['mesa' => 1, 'cadeira' => 1],
                    'summary' => '1 Mesa, 1 Cadeira',
                    'evidence' => ['Cliente confirmou a mesa e depois pediu a cadeira extra.'],
                    'last_message_id' => $message->id,
                    'latest_ocr_result_id' => 0,
                    'generated_at' => now()->toIso8601String(),
                    'model' => 'gpt-5-nano',
                ],
            ]),
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=venda')
            ->assertOk()
            ->assertSee('1 Mesa, 1 Cadeira')
            ->assertSee('Contexto por IA');
    }

    public function test_admin_can_queue_ocr_batch_and_check_status_asynchronously(): void
    {
        Queue::fake();
        config()->set('services.openai.ocr_enabled', true);
        config()->set('services.openai.api_key', 'test-key');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'document_ocr');
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => 'Segue comprovante.',
            'media_mime_type' => 'image/png',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/ocr-batch.png',
            'stored_name' => 'ocr-batch.png',
            'display_name' => 'OCR Batch.png',
            'original_name' => 'OCR Batch.png',
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $response = $this->actingAs($user)
            ->postJson(route('admin.conversation-context-search.ocr-batches.store'), [
                'limit' => 50,
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued', 1);

        Queue::assertPushed(ProcessConversationAttachmentOcr::class, function (ProcessConversationAttachmentOcr $job) use ($attachment) {
            return $job->attachmentId === $attachment->id && $job->force === false;
        });

        $batchKey = $response->json('batch_key');

        $this->actingAs($user)
            ->getJson(route('admin.conversation-context-search.ocr-batches.show', ['batchKey' => $batchKey]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('finished', false)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('counts.processing', 0)
            ->assertJsonPath('counts.completed', 0);
    }

    public function test_admin_can_queue_sale_analysis_batch_and_check_status_asynchronously(): void
    {
        Queue::fake();
        config()->set('services.openai.sales_analysis_enabled', true);
        config()->set('services.openai.api_key', 'test-key');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'ai_summary');
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $response = $this->actingAs($user)
            ->postJson(route('admin.conversation-context-search.sale-analysis-batches.store'), [
                'limit' => 20,
                'force' => true,
                'filters' => [
                    'context' => 'mesa',
                ],
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued', 1);

        Queue::assertPushed(ProcessConversationSaleAnalysis::class, function (ProcessConversationSaleAnalysis $job) use ($conversation) {
            return $job->conversationId === $conversation->id && $job->force === true;
        });

        $batchKey = $response->json('batch_key');

        $this->actingAs($user)
            ->getJson(route('admin.conversation-context-search.sale-analysis-batches.show', ['batchKey' => $batchKey]))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('queued', 1)
            ->assertJsonPath('finished', false)
            ->assertJsonPath('counts.pending', 1)
            ->assertJsonPath('counts.completed', 0);
    }

    public function test_context_search_identifies_junina_sale_items_from_customer_messages_only(): void
    {
        $conversation = $this->createConversation();
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => '*Secretaria* - Informacoes sobre o Juninao: Mesa com 4 lugares R$60,00. Bingao R$20,00.',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(5),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Boa tarde, vou querer duas mesas, 3 cadeiras e 1 bingao.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => ConversationMessage::query()->where('conversation_id', $conversation->id)->latest('id')->value('id'),
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/juninao.png',
            'stored_name' => 'juninao.png',
            'display_name' => 'Comprovante Juninao.png',
            'original_name' => 'Comprovante Juninao.png',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $attachment->conversation_message_id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Pix enviado R$ 200,00 para APM da ETEC.',
            'searchable_text' => 'pix enviado r$ 200,00 apm etec comprovante',
            'extracted_data' => [
                'raw_text' => 'Pix enviado R$ 200,00 para APM da ETEC.',
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '200.00',
                'payer_name' => 'Cliente Teste',
                'transaction_id' => 'tx-juninao-1',
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=juninao&has_sale_items=1')
            ->assertOk()
            ->assertSee('Maria Silva')
            ->assertSee('2 Mesas')
            ->assertSee('3 Cadeiras')
            ->assertSee('1 Bingao')
            ->assertSee('R$ 200,00')
            ->assertSee('Valor bateu')
            ->assertDontSee('Pago a menor')
            ->assertSee('Cliente Teste')
            ->assertSee('tx-juninao-1')
            ->assertSee('Boa tarde, vou querer duas mesas');
    }

    public function test_context_search_ignores_menu_prices_and_implausible_sale_quantities(): void
    {
        $conversation = $this->createConversation();
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Informacoes sobre o Juninao: Mesa com 4 lugares R$60,00. Ate 2 adicionais de cadeira por mesa R$20,00. Bingao R$20,00. CNPJ 14858360000133.',
            'status' => 'received',
            'received_at' => now()->subMinutes(5),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Pode separar 65 mesas para o telefone 5517991629804?',
            'status' => 'received',
            'received_at' => now()->subMinutes(4),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer 1 mesa e 2 cadeiras.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=juninao&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Mesa')
            ->assertSee('2 Cadeiras')
            ->assertSee('R$ 100,00')
            ->assertDontSee('65 Mesas');
    }

    public function test_context_report_treats_table_number_as_reference_not_quantity(): void
    {
        $conversation = $this->createConversation();
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Gostaria de adicionar uma cadeira na mesa 65 no nome Lorena Pegoraro Rocha das Neves.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=Lorena&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Cadeira')
            ->assertSee('R$ 20,00')
            ->assertDontSee('65 Mesas');
    }

    public function test_context_report_interprets_five_seat_table_as_one_extra_chair(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vai ser uma mesa de 5 lugares.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-5-lugares.png',
            'stored_name' => 'mesa-5-lugares.png',
            'display_name' => 'Mesa 5 lugares.png',
            'original_name' => 'Mesa 5 lugares.png',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 80,00',
            'searchable_text' => 'comprovante pix r$ 80,00',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '80.00',
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=lugares&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Mesa, 1 Cadeira')
            ->assertSee('R$ 80,00')
            ->assertSee('Valor bateu')
            ->assertDontSee('Pago a maior');
    }

    public function test_context_report_sums_multiple_receipts_from_same_sale_message(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vai ser uma mesa de 5 lugares.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $firstAttachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-5-lugares-a.png',
            'stored_name' => 'mesa-5-lugares-a.png',
            'display_name' => 'Mesa 5 lugares A.png',
            'original_name' => 'Mesa 5 lugares A.png',
        ]);
        $secondAttachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-5-lugares-b.png',
            'stored_name' => 'mesa-5-lugares-b.png',
            'display_name' => 'Mesa 5 lugares B.png',
            'original_name' => 'Mesa 5 lugares B.png',
        ]);

        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $firstAttachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 60,00',
            'searchable_text' => 'comprovante pix r$ 60,00 tx mesa',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '60.00',
                'transaction_id' => 'tx-mesa-1',
            ],
            'processed_at' => now(),
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $secondAttachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 20,00',
            'searchable_text' => 'comprovante pix r$ 20,00 tx cadeira',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '20.00',
                'transaction_id' => 'tx-cadeira-1',
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=lugares&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Mesa, 1 Cadeira')
            ->assertSee('R$ 80,00')
            ->assertSee('2 comprovante(s)')
            ->assertSee('Valor bateu');
    }

    public function test_context_report_deduplicates_duplicate_receipts_from_same_payment(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $firstAttachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-duplicada-a.png',
            'stored_name' => 'mesa-duplicada-a.png',
            'display_name' => 'Mesa duplicada A.png',
            'original_name' => 'Mesa duplicada A.png',
        ]);
        $secondAttachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-duplicada-b.pdf',
            'stored_name' => 'mesa-duplicada-b.pdf',
            'display_name' => 'Mesa duplicada B.pdf',
            'original_name' => 'Mesa duplicada B.pdf',
        ]);

        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $firstAttachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 60,00',
            'searchable_text' => 'comprovante pix r$ 60,00 tx duplicada',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '60.00',
                'payer_name' => 'Lorena Pegoraro',
                'transaction_id' => 'tx-duplicada-1',
            ],
            'processed_at' => now(),
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $secondAttachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 60,00',
            'searchable_text' => 'comprovante pix r$ 60,00 tx duplicada pdf',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '60.00',
                'payer_name' => 'Lorena Pegoraro',
                'transaction_id' => 'tx-duplicada-1',
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=mesa&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Mesa')
            ->assertSee('R$ 60,00')
            ->assertSee('1 comprovante(s)')
            ->assertSee('Valor bateu')
            ->assertDontSee('R$ 120,00');
    }

    public function test_context_report_does_not_double_count_repeated_single_table_before_payment(): void
    {
        $conversation = $this->createConversation();

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa para o juninao',
            'status' => 'received',
            'received_at' => now()->subMinutes(15),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => '*Secretaria* - Informacoes sobre o Juninao: Mesa com 4 lugares R$60,00.',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(14),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer uma mesa',
            'status' => 'received',
            'received_at' => now()->subMinutes(10),
        ]);
        $paymentMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'document',
            'body' => 'Lorena Pegoraro, comprei por indicacao do 1 ADM noturno',
            'media_mime_type' => 'application/pdf',
            'status' => 'received',
            'received_at' => now()->subMinutes(8),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 2400,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mesa-unica.pdf',
            'stored_name' => 'mesa-unica.pdf',
            'display_name' => 'mercadopago_comprovante_000.pdf',
            'original_name' => 'mercadopago_comprovante_000.pdf',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $paymentMessage->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante Pix R$ 60,00',
            'searchable_text' => 'comprovante pix r$ 60,00',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => '60.00',
                'payer_name' => 'Lorena Pegoraro',
            ],
            'processed_at' => now()->subMinutes(7),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=juninao&has_sale_items=1')
            ->assertOk()
            ->assertSee('1 Mesa')
            ->assertSee('R$ 60,00')
            ->assertSee('Valor bateu')
            ->assertDontSee('2 Mesas');
    }

    public function test_context_report_reads_payment_amount_only_from_currency_context(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Vou querer 1 mesa.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/mercado-pago.png',
            'stored_name' => 'mercado-pago.png',
            'display_name' => 'Mercado Pago.png',
            'original_name' => 'Mercado Pago.png',
        ]);
        ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'Comprovante de Pix 3/julho/2026 R$ 60 De Maria CPF: ***.966.748-** Para Apm da E T e C ID E10573521',
            'searchable_text' => 'comprovante pix r$ 60 cpf 966 748',
            'extracted_data' => [
                'is_payment_receipt' => true,
                'payment_method' => 'pix',
                'amount' => null,
            ],
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=pix&has_sale_items=1')
            ->assertOk()
            ->assertSee('R$ 60,00')
            ->assertSee('Valor bateu')
            ->assertDontSee('R$ 966,74');
    }

    public function test_context_search_shows_received_attachment_actions_without_opening_conversation(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => 'Segue comprovante pix.',
            'media_mime_type' => 'image/png',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 1200,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/comprovante-pix.png',
            'stored_name' => 'comprovante-pix.png',
            'display_name' => 'Comprovante Pix.png',
            'original_name' => 'Comprovante Pix.png',
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=pix&has_inbound_attachment=1')
            ->assertOk()
            ->assertSee('Comprovante Pix.png')
            ->assertSee(route('conversations.attachments.show', [$conversation, $attachment]), false)
            ->assertSee(route('conversations.attachments.show', [$conversation, $attachment]).'?download=1', false);
    }

    public function test_openai_ocr_service_processes_image_attachment_without_real_network(): void
    {
        Storage::fake('local');
        config()->set('services.openai.ocr_enabled', true);
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.ocr_model', 'gpt-4.1-mini');

        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'document_ocr');
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => null,
            'media_mime_type' => 'image/png',
            'status' => 'received',
            'received_at' => now(),
        ]);
        Storage::disk('local')->put('receipts/pix.png', 'fake-image-bytes');
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/pix.png',
            'stored_name' => 'pix.png',
            'display_name' => 'Comprovante Pix.png',
            'original_name' => 'Comprovante Pix.png',
        ]);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'id' => 'resp_ocr_123',
                'model' => 'gpt-4.1-mini',
                'output_text' => json_encode([
                    'raw_text' => 'Comprovante Pix pago em 04/07/2026.',
                    'is_payment_receipt' => true,
                    'payment_method' => 'pix',
                    'amount' => '99.90',
                    'paid_at' => '2026-07-04 10:30',
                    'payer_name' => 'Maria Silva',
                    'recipient_name' => 'Escola',
                    'pix_key' => 'financeiro@example.test',
                    'transaction_id' => 'tx-999',
                    'confidence' => 0.91,
                ]),
                'usage' => [
                    'input_tokens' => 1200,
                    'output_tokens' => 160,
                    'total_tokens' => 1360,
                ],
            ], 200),
        ]);

        $result = app(ConversationAttachmentOcrService::class)->process($attachment);

        $this->assertSame(ConversationAttachmentOcrResult::STATUS_COMPLETED, $result->status);
        $this->assertStringContainsString('comprovante pix', $result->searchable_text);
        $this->assertSame('financeiro@example.test', $result->extracted_data['pix_key']);
        $this->assertDatabaseHas('api_usage_logs', [
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'provider' => 'openai',
            'feature' => 'attachment_ocr',
            'model' => 'gpt-4.1-mini',
            'input_tokens' => 1200,
            'output_tokens' => 160,
            'total_tokens' => 1360,
        ]);

        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/responses'
            && $request['model'] === 'gpt-4.1-mini');
    }

    public function test_openai_ocr_service_does_not_reprocess_existing_result_by_default(): void
    {
        Storage::fake('local');
        config()->set('services.openai.ocr_enabled', true);
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.ocr_model', 'gpt-4.1-mini');

        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'image',
            'body' => null,
            'media_mime_type' => 'image/png',
            'status' => 'received',
            'received_at' => now(),
        ]);
        Storage::disk('local')->put('receipts/pix.png', 'fake-image-bytes');
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'file_size' => 16,
            'storage_disk' => 'local',
            'storage_path' => 'receipts/pix.png',
            'stored_name' => 'pix.png',
            'display_name' => 'Comprovante Pix.png',
            'original_name' => 'Comprovante Pix.png',
        ]);
        $existing = ConversationAttachmentOcrResult::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4.1-mini',
            'status' => ConversationAttachmentOcrResult::STATUS_COMPLETED,
            'raw_text' => 'OCR ja processado.',
            'searchable_text' => 'ocr ja processado',
            'processed_at' => now(),
        ]);

        Http::fake();

        $result = app(ConversationAttachmentOcrService::class)->process($attachment);

        $this->assertSame($existing->id, $result->id);
        $this->assertSame('OCR ja processado.', $result->raw_text);
        Http::assertNothingSent();
    }

    public function test_conversation_index_shows_unassigned_conversation_for_eligible_user(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Augusto',
        ]);

        $conversation->currentDepartment->users()->attach($user->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Maria Silva')
            ->assertSee('Sem responsável');
    }

    public function test_admin_can_start_outbound_conversation_with_existing_contact(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'outbound-start-123',
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post('/conversations/start', [
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'department_id' => $conversation->current_department_id,
                'contact_id' => $conversation->contact_id,
                'body' => 'Bom dia! Estamos entrando em contato pela secretaria.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_user_id' => $user->id,
            'body' => '*Augusto - Secretaria* - Bom dia! Estamos entrando em contato pela secretaria.',
            'status' => 'sent',
            'external_message_id' => 'outbound-start-123',
        ]);

        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.example.test/message/sendText/school-main');
    }

    public function test_admin_can_start_outbound_conversation_with_new_contact_phone(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'outbound-start-456',
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->post('/conversations/start', [
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'department_id' => $conversation->current_department_id,
                'contact_name' => 'Joao Oliveira',
                'contact_phone' => '+55 (11) 98888-7777',
                'body' => 'Ola, Joao! Seja bem-vindo ao atendimento.',
            ])
            ->assertRedirect();

        $newContact = Contact::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('phone', '5511988887777')
            ->firstOrFail();

        $newConversation = Conversation::query()
            ->where('organization_id', $conversation->organization_id)
            ->where('contact_id', $newContact->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $newConversation->id,
            'direction' => 'outbound',
            'sender_user_id' => $user->id,
            'body' => '*Augusto - Secretaria* - Ola, Joao! Seja bem-vindo ao atendimento.',
            'status' => 'sent',
            'external_message_id' => 'outbound-start-456',
        ]);
    }

    public function test_start_outbound_conversation_requires_country_code_for_new_contact_phone(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->post('/conversations/start', [
                'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
                'department_id' => $conversation->current_department_id,
                'contact_name' => 'Joao Oliveira',
                'contact_phone' => '(11) 98888-7777',
                'body' => 'Ola, Joao! Seja bem-vindo ao atendimento.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('contacts', [
            'organization_id' => $conversation->organization_id,
            'phone' => '5511988887777',
        ]);
    }

    public function test_conversation_show_renders_sweetalert_confirmations_for_sensitive_actions(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('data-swal-confirm', false)
            ->assertSee('Assumir atendimento')
            ->assertSee('Encerrar');
    }

    public function test_user_can_create_internal_request_from_portal(): void
    {
        $conversation = $this->createConversation();
        $internalDepartment = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
            'is_internal_entry' => true,
            'sort_order' => 2,
        ]);

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Carlos RH',
        ]);

        $this->actingAs($user)
            ->post('/internal-requests', [
                'request_type' => 'request',
                'department_id' => $internalDepartment->id,
                'subject' => 'Declaracao funcional',
                'priority' => 'normal',
                'body' => 'Preciso de uma declaracao para apresentar no banco.',
            ])
            ->assertRedirect();

        $internalConversation = Conversation::query()
            ->where('origin', 'internal_portal')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($user->id, $internalConversation->requester_user_id);
        $this->assertSame($internalDepartment->id, $internalConversation->current_department_id);
        $this->assertNull($internalConversation->whatsapp_instance_id);
        $this->assertSame('request', $internalConversation->metadata['internal_request_type'] ?? null);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $internalConversation->id,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'body' => 'Preciso de uma declaracao para apresentar no banco.',
            'whatsapp_instance_id' => null,
        ]);
    }

    public function test_requester_can_view_and_reply_to_own_internal_request(): void
    {
        $conversation = $this->createConversation();
        $internalDepartment = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_internal_entry' => true,
            'sort_order' => 2,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Solicitante Interno',
        ]);
        $responsible = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Responsavel TI',
        ]);
        $internalDepartment->users()->attach($responsible->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'responsible',
            'is_active' => true,
        ]);

        $internalConversation = Conversation::query()->create([
            'organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => null,
            'contact_id' => null,
            'requester_user_id' => $requester->id,
            'current_department_id' => $internalDepartment->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Erro no sistema',
            'origin' => 'internal_portal',
            'last_message' => 'Nao consigo acessar o sistema.',
            'last_message_at' => now(),
            'unread_count' => 1,
            'metadata' => [
                'requester_name' => $requester->name,
            ],
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $internalConversation->id,
            'department_id' => $internalDepartment->id,
            'whatsapp_instance_id' => null,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'sender_user_id' => $requester->id,
            'message_type' => 'text',
            'body' => 'Nao consigo acessar o sistema.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->actingAs($requester)
            ->get("/conversations/{$internalConversation->id}")
            ->assertOk()
            ->assertSee('Erro no sistema');

        $this->actingAs($requester)
            ->postJson("/conversations/{$internalConversation->id}/messages", [
                'body' => 'Consegue verificar para mim?',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $internalConversation->id,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'body' => 'Consegue verificar para mim?',
        ]);

        $this->actingAs($responsible)
            ->postJson("/conversations/{$internalConversation->id}/messages", [
                'body' => 'Estamos verificando o acesso.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $internalConversation->id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'body' => '*'.$responsible->name.' - TI* - Estamos verificando o acesso.',
            'status' => 'sent_simulated',
        ]);
    }

    public function test_internal_portal_tickets_do_not_mix_messages_between_conversations(): void
    {
        $conversation = $this->createConversation();
        $internalDepartment = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'TI Interno',
            'slug' => 'ti-interno',
            'is_active' => true,
            'is_internal_entry' => true,
            'is_ticket_department' => true,
            'sort_order' => 2,
        ]);

        $requester = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Solicitante Interno',
        ]);

        $firstConversation = Conversation::query()->create([
            'organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => null,
            'contact_id' => null,
            'requester_user_id' => $requester->id,
            'current_department_id' => $internalDepartment->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Primeiro ticket',
            'origin' => 'internal_portal',
            'last_message' => 'Primeira mensagem',
            'last_message_at' => now(),
            'unread_count' => 1,
            'metadata' => [
                'internal_request_type' => 'ticket',
                'requester_name' => $requester->name,
            ],
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $firstConversation->id,
            'department_id' => $internalDepartment->id,
            'whatsapp_instance_id' => null,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'sender_user_id' => $requester->id,
            'message_type' => 'text',
            'body' => 'Mensagem exclusiva do primeiro ticket',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $secondConversation = Conversation::query()->create([
            'organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => null,
            'contact_id' => null,
            'requester_user_id' => $requester->id,
            'current_department_id' => $internalDepartment->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Segundo ticket',
            'origin' => 'internal_portal',
            'last_message' => 'Segunda mensagem',
            'last_message_at' => now(),
            'unread_count' => 1,
            'metadata' => [
                'internal_request_type' => 'ticket',
                'requester_name' => $requester->name,
            ],
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $secondConversation->id,
            'department_id' => $internalDepartment->id,
            'whatsapp_instance_id' => null,
            'direction' => 'inbound',
            'sender_type' => 'requester',
            'sender_user_id' => $requester->id,
            'message_type' => 'text',
            'body' => 'Mensagem exclusiva do segundo ticket',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->actingAs($requester)
            ->get("/conversations/{$secondConversation->id}")
            ->assertOk()
            ->assertSee('CHM-')
            ->assertSee('Mensagem exclusiva do segundo ticket')
            ->assertDontSee('Mensagem exclusiva do primeiro ticket');
    }

    public function test_sidebar_shows_department_attachments_but_hides_management_items_for_attendant(): void
    {
        $conversation = $this->createConversation();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $conversation->currentDepartment->users()->attach($attendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($attendant)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Anexos')
            ->assertSee('sidebar-attachments-link', false)
            ->assertDontSee('Departamentos')
            ->assertDontSee('Alunos')
            ->assertDontSee('Contatos')
            ->assertDontSee('Atendentes')
            ->assertSee('Empresas clientes')
            ->assertDontSee('Instancias WhatsApp');
    }

    public function test_sidebar_shows_attachment_menu_for_department_responsible(): void
    {
        $conversation = $this->createConversation();
        $responsible = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);
        $conversation->currentDepartment->users()->attach($responsible->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'responsible',
            'is_active' => true,
        ]);

        $this->actingAs($responsible)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Anexos')
            ->assertDontSee('Alunos')
            ->assertDontSee('Contatos')
            ->assertSee('Empresas clientes')
            ->assertDontSee('Instancias WhatsApp');
    }

    public function test_sidebar_for_department_manager_shows_only_operational_catalogs_and_department_settings(): void
    {
        $conversation = $this->createConversation();
        $departmentManager = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'is_active' => true,
        ]);

        $conversation->currentDepartment->users()->attach($departmentManager->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($departmentManager)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Central WhatsApp')
            ->assertSee('Anexos')
            ->assertSee('Alunos')
            ->assertSee('Contatos')
            ->assertSee('Empresas')
            ->assertDontSee('Atendentes')
            ->assertDontSee('Instancias WhatsApp')
            ->assertDontSee('Solicitacoes LGPD')
            ->assertSee('Automacoes e mensagens')
            ->assertSee('Canais e filas');
    }

    public function test_system_manager_with_department_scope_uses_restricted_department_manager_menu(): void
    {
        $conversation = $this->createConversation();
        $departmentManager = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_MANAGER,
            'is_active' => true,
        ]);

        $conversation->currentDepartment->users()->attach($departmentManager->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($departmentManager)
            ->get('/conversations')
            ->assertOk()
            ->assertSee('Central WhatsApp')
            ->assertSee('Anexos')
            ->assertSee('Alunos')
            ->assertSee('Contatos')
            ->assertSee('Empresas')
            ->assertSee('Automacoes e mensagens')
            ->assertSee('Canais e filas')
            ->assertDontSee('Atendentes')
            ->assertDontSee('Instancias WhatsApp')
            ->assertDontSee('Solicitacoes LGPD')
            ->assertDontSee('Relatorios e SLA');
    }

    public function test_department_manager_variables_screen_hides_new_department_action(): void
    {
        $conversation = $this->createConversation();
        $departmentManager = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_MANAGER,
        ]);

        $conversation->currentDepartment->users()->attach($departmentManager->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $this->actingAs($departmentManager)
            ->get('/settings/departments')
            ->assertOk()
            ->assertSee('Minha fila')
            ->assertSee('Editar parametros')
            ->assertDontSee('Novo departamento');
    }

    public function test_conversation_index_refresh_returns_updated_blocks(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->getJson('/conversations/refresh')
            ->assertOk()
            ->assertJsonStructure([
                'stats_html',
                'mine_html',
                'list_html',
                'refreshed_at',
            ])
            ->assertSee('Aguardando')
            ->assertSee('Maria Silva');
    }

    public function test_conversation_show_renders_messages_and_contact_sidebar(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Preciso de atendimento.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Preciso de atendimento.')
            ->assertSee('Contato')
            ->assertSee('Operacional');
    }

    public function test_attendant_can_update_contact_and_link_students_classrooms_and_tags(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $existingStudent = Student::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Aluno Existente',
            'is_active' => true,
        ]);
        $existingClassroom = Classroom::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => '1A DS',
            'is_active' => true,
        ]);
        $existingTag = Tag::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'color' => 'slate',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->put("/conversations/{$conversation->id}/contact", [
                'name' => 'Samara Felicio',
                'phone' => '(55) 17 99783-1152',
                'email' => 'samara@example.test',
                'document' => '123.456.789-00',
                'contact_type' => 'parent',
                'relationship' => 'Mae',
                'notes' => 'Contato principal da familia.',
                'student_ids' => [$existingStudent->id],
                'new_students' => "Aluno Novo\nAluno Extra",
                'classroom_ids' => [$existingClassroom->id],
                'new_classrooms' => '2B ADM, 3C INFO',
                'tag_ids' => [$existingTag->id],
                'new_tags' => 'prioritario, rematricula',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $contact = app(SchoolContactCompatibility::class)->hydrate($conversation->contact()->with(['tags'])->firstOrFail());

        $this->assertSame('Samara Felicio', $contact->name);
        $this->assertSame('5517997831152', $contact->phone);
        $this->assertSame('samara@example.test', $contact->email);
        $this->assertSame('123.456.789-00', $contact->document);
        $this->assertSame('parent', $contact->contact_type);
        $this->assertSame('Mae', $contact->relationship);
        $this->assertSame('Contato principal da familia.', $contact->notes);
        $this->assertSame('Aluno Existente', $contact->student_name);
        $this->assertCount(3, $contact->students);
        $this->assertCount(3, $contact->classrooms);
        $this->assertCount(3, $contact->tags);

        $this->assertDatabaseHas('students', [
            'organization_id' => $conversation->organization_id,
            'name' => 'Aluno Novo',
        ]);
        $this->assertDatabaseHas('classrooms', [
            'organization_id' => $conversation->organization_id,
            'name' => '2B ADM',
        ]);
        $this->assertDatabaseHas('tags', [
            'organization_id' => $conversation->organization_id,
            'name' => 'prioritario',
        ]);
    }

    public function test_contact_can_be_marked_as_candidate_without_student_links(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->put("/conversations/{$conversation->id}/contact", [
                'name' => 'Juliana Rocha',
                'phone' => '5511998887777',
                'email' => 'juliana@example.test',
                'document' => '',
                'contact_type' => 'candidate',
                'relationship' => '',
                'notes' => 'Contato de candidatura sem aluno vinculado.',
                'student_ids' => [],
                'new_students' => '',
                'classroom_ids' => [],
                'new_classrooms' => '',
                'tag_ids' => [],
                'new_tags' => '',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $contact = app(SchoolContactCompatibility::class)->hydrate($conversation->contact()->with(['tags'])->firstOrFail());

        $this->assertSame('candidate', $contact->contact_type);
        $this->assertSame('Juliana Rocha', $contact->name);
        $this->assertTrue($contact->students->isEmpty());
        $this->assertTrue($contact->classrooms->isEmpty());
        $this->assertTrue($contact->tags->isEmpty());
    }

    public function test_conversation_contact_modal_renders_student_prefill_attributes(): void
    {
        $conversation = $this->createConversation();
        $student = Student::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Leonardo Campos',
            'phone' => '5511988877665',
            'email' => 'leonardo@example.test',
            'document' => '12345678900',
            'contact_type' => 'student',
            'relationship' => 'student',
            'notes' => 'Aluno com dados para pre-preenchimento.',
            'is_active' => true,
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('data-prefill-name="'.$student->name.'"', false)
            ->assertSee('data-prefill-phone="'.$student->phone.'"', false)
            ->assertSee('data-prefill-email="'.$student->email.'"', false)
            ->assertSee('data-prefill-type="'.$student->contact_type.'"', false);
    }

    public function test_conversation_show_renders_transfer_hierarchy_and_timeline_context(): void
    {
        $conversation = $this->createConversation();
        $finance = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $coordination = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $conversation->current_department_id,
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $currentAttendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Atendente Atual',
        ]);
        $specialist = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Especialista Coordenacao',
        ]);
        $manager = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Admin Geral',
        ]);

        $conversation->currentDepartment->users()->attach($currentAttendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'job_title' => 'Atendimento inicial',
            'hierarchy_level' => 100,
            'is_active' => true,
        ]);
        $conversation->currentDepartment->users()->attach($manager->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'manager',
            'job_title' => 'Gestor',
            'hierarchy_level' => 10,
            'is_active' => true,
        ]);
        $coordination->users()->attach($specialist->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'responsible',
            'job_title' => 'Coordenador',
            'hierarchy_level' => 20,
            'is_active' => true,
        ]);

        $conversation->forceFill([
            'assigned_user_id' => $currentAttendant->id,
        ])->save();

        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'user_id' => $manager->id,
            'event_type' => 'conversation.reopened',
            'description' => 'Conversa reaberta automaticamente por nova mensagem recebida em ate 24 horas.',
            'from_department_id' => $finance->id,
            'to_department_id' => $conversation->current_department_id,
            'metadata' => [
                'source' => 'webhook',
            ],
        ]);

        $this->actingAs($manager)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Transferir atendimento')
            ->assertSee('— Coordenacao')
            ->assertSee('Atendente Atual')
            ->assertSee('Retorno para nova triagem')
            ->assertSee('Financeiro -> Secretaria')
            ->assertSee('Visibilidade do histórico');
    }

    public function test_conversation_show_marks_inbound_messages_as_viewed_and_renders_marker(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem para visualizar.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $conversation->forceFill(['unread_count' => 3])->save();

        $response = $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Mensagens visualizadas')
            ->assertSee('data-viewed-after-message-id="'.$message->id.'"', false);

        $this->assertStringContainsString(
            'Mensagens visualizadas',
            $response->getContent()
        );
        $this->assertLessThan(
            strpos($response->getContent(), 'Mensagem para visualizar.'),
            strpos($response->getContent(), 'Mensagens visualizadas')
        );
        $this->assertNotNull($message->refresh()->read_at);
        $this->assertSame(0, $conversation->refresh()->unread_count);
    }

    public function test_latest_messages_endpoint_returns_new_rendered_messages(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $oldMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem ja carregada.',
            'status' => 'received',
            'received_at' => now()->subMinute(),
        ]);

        $newMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem nova via webhook.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $this->actingAs($user)
            ->getJson("/conversations/{$conversation->id}/messages/latest?after_id={$oldMessage->id}")
            ->assertOk()
            ->assertJsonPath('last_message_id', $newMessage->id)
            ->assertJsonCount(1, 'messages')
            ->assertSee('Mensagem nova via webhook.')
            ->assertDontSee('Mensagem ja carregada.');
    }

    public function test_polling_updates_reply_permission_after_incoming_reopen_without_reloading(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $conversation->update(['status' => 'closed', 'closed_at' => now()]);
        $this->actingAs($user)->getJson("/conversations/{$conversation->id}/messages/latest")
            ->assertOk()->assertJsonPath('conversation.can_reply', false)
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', true);
        app(ConversationService::class)->findOrCreateForIncomingMessage(
            $conversation->contact, $conversation->whatsappInstance, ['body' => 'Voltei', 'received_at' => now()],
        );
        $this->getJson("/conversations/{$conversation->id}/messages/latest")
            ->assertOk()->assertJsonPath('conversation.can_reply', true)
            ->assertJsonPath('conversation.can_close', true)->assertJsonPath('conversation.can_reopen', false);
        $conversation->refresh()->update(['status' => 'closed', 'closed_at' => now()]);
        $this->getJson("/conversations/{$conversation->id}/messages/latest")
            ->assertOk()->assertJsonPath('conversation.can_reply', false)
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', true);
    }

    public function test_polling_keeps_viewer_read_only_and_rejects_other_tenant(): void
    {
        $conversation = $this->createConversation();
        $viewer = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_VIEWER]);
        $viewer->departments()->attach($conversation->current_department_id, [
            'organization_id' => $conversation->organization_id, 'is_active' => true, 'role' => 'attendant',
        ]);
        $this->actingAs($viewer)->getJson("/conversations/{$conversation->id}/messages/latest")
            ->assertOk()->assertJsonPath('conversation.can_reply', false)
            ->assertJsonPath('conversation.can_close', false)->assertJsonPath('conversation.can_reopen', false);
        $other = Organization::create(['name' => 'Other tenant', 'is_active' => true, 'plan' => 'pro']);
        $foreign = User::factory()->create(['organization_id' => $other->id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($foreign)->getJson("/conversations/{$conversation->id}/messages/latest")->assertForbidden();
    }

    public function test_attendant_can_send_outbound_message_from_panel(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-message-123',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/messages", [
                'body' => 'Ola, vamos ajudar por aqui.',
            ])->assertRedirect("/conversations/{$conversation->id}");

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'body' => '*Augusto - Secretaria* - Ola, vamos ajudar por aqui.',
            'status' => 'sent',
            'external_message_id' => 'evo-message-123',
        ]);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.sent',
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://evolution.example.test/message/sendText/school-main'
                && $request->hasHeader('apikey', 'secret')
                && $request['number'] === '5511999999999'
                && $request['text'] === '*Augusto - Secretaria* - Ola, vamos ajudar por aqui.';
        });
    }

    public function test_first_reply_automatically_assigns_department_queue_conversation(): void
    {
        $conversation = $this->createConversation();
        $conversation->forceFill(['metadata' => [
            'awaiting_department_selection' => true,
            'department_selection_prompted_at' => now()->toISOString(),
        ]])->save();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Atendente da fila',
        ]);
        $conversation->currentDepartment->users()->attach($attendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-auto-assigned-message',
                ],
            ]),
        ]);

        $this->actingAs($attendant)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Vou cuidar deste atendimento.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $conversation->refresh();

        $this->assertSame($attendant->id, $conversation->assigned_user_id);
        $this->assertNotNull($conversation->assigned_at);
        $this->assertSame('open', $conversation->status);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.assigned',
            'user_id' => $attendant->id,
            'to_user_id' => $attendant->id,
            'description' => 'Atendimento assumido automaticamente na primeira resposta.',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_user_id' => $attendant->id,
            'status' => 'sent',
        ]);
    }

    public function test_reply_does_not_replace_an_existing_conversation_assignee(): void
    {
        $conversation = $this->createConversation();
        $assignedUser = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $manager = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Gestor',
        ]);
        $conversation->forceFill([
            'assigned_user_id' => $assignedUser->id,
            'assigned_at' => now()->subMinute(),
            'status' => 'open',
        ])->save();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-manager-message',
                ],
            ]),
        ]);

        $this->actingAs($manager)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Apenas complementando a resposta.',
            ])
            ->assertOk();

        $this->assertSame($assignedUser->id, $conversation->refresh()->assigned_user_id);
        $this->assertDatabaseCount('conversation_events', 1);
    }

    public function test_attendant_can_send_outbound_message_with_ajax_response(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-message-ajax',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => "Linha 1\nLinha 2",
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent')
            ->assertSee('*Augusto - Secretaria* - Linha 1')
            ->assertSee('Linha 2');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => "*Augusto - Secretaria* - Linha 1\nLinha 2",
            'status' => 'sent',
        ]);
    }

    public function test_attendant_can_send_document_attachment_from_panel(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-media-123',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/attachments", [
                'body' => 'Segue o documento solicitado.',
                'attachment' => UploadedFile::fake()->create('Boletim Escolar 2026.pdf', 512, 'application/pdf'),
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $message = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('message_type', 'document')
            ->firstOrFail();

        $attachment = ConversationAttachment::query()
            ->where('conversation_message_id', $message->id)
            ->firstOrFail();

        $this->assertSame('sent', $message->status);
        $this->assertSame('*Augusto - Secretaria* - Segue o documento solicitado.', $message->body);
        $this->assertSame('Boletim Escolar 2026.pdf', $attachment->display_name);
        $this->assertSame('Boletim Escolar 2026.pdf', $attachment->original_name);
        $this->assertStringContainsString('.pdf', $attachment->stored_name);

        Storage::disk('local')->assertExists($attachment->storage_path);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.example.test/message/sendMedia/school-main');
    }

    public function test_attendant_can_send_multiple_attachments_in_selected_order(): void
    {
        Storage::fake('local');
        config(['event_engine.enabled' => false]);
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);
        Http::fake([
            'https://evolution.example.test/message/sendMedia/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'batch-1']], 200)
                ->push(['key' => ['id' => 'batch-2']], 200)
                ->push(['key' => ['id' => 'batch-3']], 200),
        ]);

        $response = $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'body' => 'Documentos do lote.',
            'attachments' => [
                UploadedFile::fake()->create('primeiro.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('segundo.pdf', 11, 'application/pdf'),
                UploadedFile::fake()->create('terceiro.pdf', 12, 'application/pdf'),
            ],
        ])->assertOk()->assertJsonPath('success', true)->assertJsonCount(3, 'results');

        $messages = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->orderBy('id')
            ->with('attachments')
            ->get();
        $this->assertSame(['primeiro.pdf', 'segundo.pdf', 'terceiro.pdf'], $messages->map(fn ($message) => $message->attachments->sole()->original_name)->all());
        $this->assertSame(['batch-1', 'batch-2', 'batch-3'], $messages->pluck('external_message_id')->all());
        $this->assertSame([0, 1, 2], $messages->map(fn ($message) => $message->payload['attachment_batch']['index'])->all());
        $this->assertSame([1, 2, 3], $messages->map(fn ($message) => $message->payload['attachment_batch']['position'])->all());
        $this->assertSame('*Augusto - Secretaria* - Documentos do lote.', $messages[0]->body);
        $this->assertNull($messages[1]->body);
        $this->assertNull($messages[2]->body);
        $this->assertSame($messages->pluck('id')->all(), $response->json('results.*.message.id'));
        $this->assertSame(3, $conversation->attachments()->count());
        $usage = OrganizationStorageUsage::query()->where('organization_id', $conversation->organization_id)->firstOrFail();
        $this->assertSame(33 * 1024, (int) $usage->used_bytes);
        $this->assertSame(0, (int) $usage->reserved_bytes);
        Http::assertSentCount(3);
    }

    public function test_multiple_attachment_send_allows_partial_failure_and_retries_only_failed_item(): void
    {
        Storage::fake('local');
        config(['event_engine.enabled' => false]);
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);
        Http::fake([
            'https://evolution.example.test/message/sendMedia/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'partial-1']], 200)
                ->push(['message' => 'arquivo rejeitado'], 422)
                ->push(['key' => ['id' => 'partial-3']], 200)
                ->push(['key' => ['id' => 'partial-retry']], 200),
        ]);

        $response = $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('ok-1.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('falha.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('ok-2.pdf', 10, 'application/pdf'),
            ],
        ])->assertStatus(207)
            ->assertJsonPath('success', false)
            ->assertJsonPath('partial', true)
            ->assertJsonPath('results.0.success', true)
            ->assertJsonPath('results.1.success', false)
            ->assertJsonPath('results.1.persisted', true)
            ->assertJsonPath('results.2.success', true);

        $messages = ConversationMessage::query()->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')->orderBy('id')->get();
        $this->assertSame(['sent', 'failed', 'sent'], $messages->pluck('status')->all());
        $sentIds = [$messages[0]->external_message_id, $messages[2]->external_message_id];
        $failed = $messages[1];

        $this->actingAs($user)
            ->postJson(route('conversations.messages.retry', [$conversation, $messages[0]]))
            ->assertNotFound();

        $this->actingAs($user)
            ->postJson(route('conversations.messages.retry', [$conversation, $failed]))
            ->assertOk()
            ->assertJsonPath('message.status', 'sent');

        $messages->each->refresh();
        $this->assertSame($sentIds, [$messages[0]->external_message_id, $messages[2]->external_message_id]);
        $this->assertSame('partial-retry', $messages[1]->external_message_id);
        $this->assertSame(1, $messages[1]->payload['retry_count']);
        $this->assertSame(3, ConversationAttachment::query()->where('conversation_id', $conversation->id)->count());
        $usage = OrganizationStorageUsage::query()->where('organization_id', $conversation->organization_id)->firstOrFail();
        $this->assertSame(30 * 1024, (int) $usage->used_bytes);
        $this->assertSame(0, (int) $usage->reserved_bytes);
        Http::assertSentCount(4);
        $this->assertSame($failed->id, $response->json('results.1.message.id'));
    }

    public function test_multi_attachment_quota_rejection_happens_before_any_message_is_persisted(): void
    {
        Storage::fake('local');
        config(['storage_quota.enabled' => true, 'storage_quota.default_gb' => 0]);
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('primeiro.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('segundo.pdf', 10, 'application/pdf'),
            ],
        ])->assertUnprocessable();

        $this->assertSame(0, ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->count());
        $usage = OrganizationStorageUsage::query()->where('organization_id', $conversation->organization_id)->firstOrFail();
        $this->assertSame(0, (int) $usage->used_bytes);
        $this->assertSame(0, (int) $usage->reserved_bytes);
    }

    public function test_multiple_attachments_use_the_existing_meta_provider_flow_per_file(): void
    {
        Storage::fake('local');
        config(['event_engine.enabled' => false]);
        $conversation = $this->createConversation();
        $this->enableLegacyFeature($conversation, 'whatsapp_meta');
        $conversation->whatsappInstance->forceFill([
            'provider' => 'whatsapp_cloud_api',
            'base_url' => 'https://graph.facebook.com',
            'settings' => [
                'cloud_api_access_token' => 'cloud-access-token',
                'cloud_api_phone_number_id' => '1234567890',
                'cloud_api_version' => 'v23.0',
            ],
        ])->save();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $upload = 0;
        $send = 0;
        Http::fake(function ($request) use (&$upload, &$send) {
            if (str_ends_with($request->url(), '/media')) {
                $upload++;

                return Http::response(['id' => 'meta-media-'.$upload], 200);
            }
            $send++;

            return Http::response(['messages' => [['id' => 'meta-message-'.$send]]], 200);
        });

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('meta-1.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('meta-2.pdf', 10, 'application/pdf'),
            ],
        ])->assertOk()->assertJsonPath('results.1.message.status', 'sent');

        $this->assertSame(2, $upload);
        $this->assertSame(2, $send);
        $this->assertSame(
            ['meta-message-1', 'meta-message-2'],
            $conversation->messages()->where('direction', 'outbound')->orderBy('id')->pluck('external_message_id')->all()
        );
    }

    public function test_multiple_attachments_use_the_existing_native_evolution_go_flow_per_file(): void
    {
        Storage::fake('local');
        config(['event_engine.enabled' => false]);
        $conversation = $this->createConversation();
        $conversation->whatsappInstance->forceFill([
            'remote_instance_id' => 'native-instance',
            'settings' => ['driver' => 'evolution_go_native'],
        ])->save();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        Http::fake([
            'https://evolution.example.test/send/media' => Http::sequence()
                ->push(['data' => ['Info' => ['ID' => 'native-batch-1']]], 200)
                ->push(['data' => ['Info' => ['ID' => 'native-batch-2']]], 200),
        ]);

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('native-1.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('native-2.pdf', 10, 'application/pdf'),
            ],
        ])->assertOk()->assertJsonPath('results.1.message.status', 'sent');

        $this->assertSame(
            ['native-batch-1', 'native-batch-2'],
            $conversation->messages()->where('direction', 'outbound')->orderBy('id')->pluck('external_message_id')->all()
        );
        Http::assertSentCount(2);
    }

    public function test_multiple_attachment_limits_are_validated_before_any_message_is_created(): void
    {
        Storage::fake('local');
        config([
            'attachments.batch.max_files' => 2,
            'attachments.batch.max_total_mb' => 1,
            'attachments.max_mb.document' => 2,
        ]);
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('um.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('dois.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('tres.pdf', 10, 'application/pdf'),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('attachments');

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->create('grande-1.pdf', 600, 'application/pdf'),
                UploadedFile::fake()->create('grande-2.pdf', 600, 'application/pdf'),
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('attachments');

        config([
            'attachments.batch.max_total_mb' => 10,
            'attachments.max_mb.document' => 1,
        ]);
        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [UploadedFile::fake()->create('individual-grande.pdf', 1025, 'application/pdf')],
        ])->assertUnprocessable()->assertJsonValidationErrors('attachments.0');

        $this->assertSame(0, $conversation->messages()->count());
        $this->assertSame(0, $conversation->attachments()->count());
        Http::assertNothingSent();
    }

    public function test_conversation_composer_exposes_multiple_selection_and_individual_removal(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);

        $this->actingAs($user)->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('name="attachments[]"', false)
            ->assertSee('multiple', false)
            ->assertSee('selectedAttachmentFiles.splice', false)
            ->assertSee('remover todos');
    }

    public function test_multiple_attachment_upload_cannot_cross_tenant_boundary(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $otherConversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $otherConversation), [
            'attachments' => [UploadedFile::fake()->create('indevido.pdf', 10, 'application/pdf')],
        ])->assertForbidden();

        $this->assertSame(0, $otherConversation->messages()->count());
        $this->assertSame(0, $otherConversation->attachments()->count());
    }

    public function test_attachment_download_respects_department_history_visibility(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $coordination = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $conversation->current_department_id,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $secretaryUser = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $conversation->currentDepartment->users()->attach($secretaryUser->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
            'can_view_descendant_histories' => false,
        ]);

        $adminUser = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Storage::disk('local')->put('whatsapp-attachments/teste/documento-interno.pdf', 'conteudo sigiloso');

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Documento interno.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('conteudo sigiloso'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/documento-interno.pdf',
            'stored_name' => 'documento-interno-a1b2c3d4.pdf',
            'display_name' => 'Documento Interno.pdf',
            'original_name' => 'Documento Interno.pdf',
        ]);

        $this->actingAs($secretaryUser)
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertForbidden();

        $this->actingAs($adminUser)
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_attendant_can_access_attachment_page_for_an_active_department_membership(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $conversation->currentDepartment->users()->attach($attendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
            'can_view_descendant_histories' => false,
        ]);

        Storage::disk('local')->put('whatsapp-attachments/teste/comprovante.pdf', 'arquivo visivel');

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Segue comprovante.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('arquivo visivel'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/comprovante.pdf',
            'stored_name' => 'comprovante-a1b2c3d4.pdf',
            'display_name' => 'Comprovante.pdf',
            'original_name' => 'Comprovante.pdf',
        ]);
        $otherDepartment = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro-anexos-atendente',
            'is_active' => true,
        ]);
        ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $otherDepartment->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 10,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/financeiro-restrito.pdf',
            'stored_name' => 'financeiro-restrito.pdf',
            'display_name' => 'Financeiro restrito.pdf',
            'original_name' => 'Financeiro restrito.pdf',
        ]);

        $this->actingAs($attendant)
            ->get('/conversations/attachments')
            ->assertOk()
            ->assertSee('arquivos dos departamentos dos quais você participa');

        $response = $this->actingAs($attendant)
            ->getJson(route('conversations.attachments.data'))
            ->assertOk()
            ->assertJsonPath('recordsTotal', 1)
            ->assertJsonCount(1, 'data');
        $this->assertStringContainsString('Comprovante.pdf', (string) $response->getContent());
        $this->assertStringNotContainsString('Financeiro restrito.pdf', (string) $response->getContent());

        $this->actingAs($attendant)
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_attachment_index_lists_only_attachments_visible_to_user_hierarchy(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $coordination = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $conversation->current_department_id,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $responsible = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Lider Secretaria',
        ]);
        $conversation->currentDepartment->users()->attach($responsible->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'responsible',
            'hierarchy_level' => 30,
            'can_view_descendant_histories' => true,
            'is_active' => true,
        ]);

        $otherAttendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
            'name' => 'Atendente Coordenacao',
        ]);

        Storage::disk('local')->put('whatsapp-attachments/teste/secretaria.pdf', 'secretaria');
        Storage::disk('local')->put('whatsapp-attachments/teste/coordenacao.pdf', 'coordenacao');

        $secretaryMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $responsible->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Arquivo da secretaria',
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        $coordinationMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $otherAttendant->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Arquivo da coordenacao',
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $secretaryMessage->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('secretaria'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/secretaria.pdf',
            'stored_name' => 'secretaria-a1.pdf',
            'display_name' => 'Secretaria.pdf',
            'original_name' => 'Secretaria.pdf',
        ]);

        ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $coordinationMessage->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('coordenacao'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/coordenacao.pdf',
            'stored_name' => 'coordenacao-b2.pdf',
            'display_name' => 'Coordenacao.pdf',
            'original_name' => 'Coordenacao.pdf',
        ]);

        $this->actingAs($responsible)
            ->get('/conversations/attachments')
            ->assertOk()
            ->assertSee('data-server-side="true"', false)
            ->assertDontSee('Secretaria.pdf')
            ->assertDontSee('Coordenacao.pdf');

        $response = $this->actingAs($responsible)
            ->getJson(route('conversations.attachments.data', [
                'draw' => 7,
                'start' => 0,
                'length' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('draw', 7)
            ->assertJsonPath('recordsTotal', 2)
            ->assertJsonPath('recordsFiltered', 2)
            ->assertJsonCount(1, 'data');

        $this->assertStringContainsString('Coordenacao.pdf', $response->json('data.0.file'));

        $filteredResponse = $this->actingAs($responsible)
            ->getJson(route('conversations.attachments.data', [
                'sender_user_id' => $otherAttendant->id,
                'draw' => 8,
                'start' => 0,
                'length' => 15,
            ]))
            ->assertOk()
            ->assertJsonPath('recordsTotal', 2)
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonCount(1, 'data');

        $this->assertStringContainsString('Coordenacao.pdf', $filteredResponse->json('data.0.file'));
        $this->assertStringNotContainsString('Secretaria.pdf', $filteredResponse->json('data.0.file'));
    }

    public function test_attachment_page_is_forbidden_without_active_department_membership(): void
    {
        $conversation = $this->createConversation();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $conversation->currentDepartment->users()->attach($attendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => false,
        ]);

        $this->actingAs($attendant)
            ->get('/conversations/attachments')
            ->assertForbidden();

        $this->actingAs($attendant)
            ->getJson(route('conversations.attachments.data'))
            ->assertForbidden();
    }

    public function test_attachment_page_and_menu_are_forbidden_without_attachment_entitlement(): void
    {
        $conversation = $this->createConversation();
        $organization = $conversation->organization;
        $settings = $organization->settings ?? [];
        $settings['feature_overrides']['attachments'] = false;
        $organization->update(['settings' => $settings]);
        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($admin)
            ->get('/conversations')
            ->assertOk()
            ->assertDontSee('Anexos dos meus departamentos');
        $this->actingAs($admin)
            ->get(route('conversations.attachments.index'))
            ->assertForbidden();
        $this->actingAs($admin)
            ->getJson(route('conversations.attachments.data'))
            ->assertForbidden();
    }

    public function test_attachment_can_be_opened_from_portal_even_when_conversation_current_department_changed(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $coordination = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'parent_department_id' => $conversation->current_department_id,
            'is_active' => true,
            'sort_order' => 2,
        ]);
        $finance = Department::query()->create([
            'organization_id' => $conversation->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'sort_order' => 3,
        ]);

        $responsible = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $conversation->currentDepartment->users()->attach($responsible->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'responsible',
            'hierarchy_level' => 30,
            'can_view_descendant_histories' => true,
            'is_active' => true,
        ]);

        Storage::disk('local')->put('whatsapp-attachments/teste/historico-coordenacao.pdf', 'historico');

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Historico de coordenacao.',
            'status' => 'received',
            'received_at' => now(),
        ]);

        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $coordination->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('historico'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/historico-coordenacao.pdf',
            'stored_name' => 'historico-coordenacao-a1.pdf',
            'display_name' => 'Historico Coordenacao.pdf',
            'original_name' => 'Historico Coordenacao.pdf',
        ]);

        $conversation->forceFill([
            'current_department_id' => $finance->id,
        ])->save();

        $this->actingAs($responsible)
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_attachment_show_recovers_encrypted_pdf_and_updates_size_before_streaming(): void
    {
        Storage::fake('local');

        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'body' => 'Documento criptografado.',
            'status' => 'received',
            'external_message_id' => 'MSG-RECOVER-001',
            'media_url' => 'https://mmg.whatsapp.net/arquivo.enc',
            'media_mime_type' => 'application/pdf',
            'payload' => [
                'data' => [
                    'message' => [
                        'documentMessage' => [
                            'fileName' => 'Contrato.pdf',
                            'mimetype' => 'application/pdf',
                        ],
                    ],
                ],
            ],
            'received_at' => now(),
        ]);

        $pdfBinary = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF";

        Storage::disk('local')->put(
            'whatsapp-attachments/teste/contrato-enc.pdf',
            'arquivo-criptografado'
        );

        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/contrato-enc.pdf',
            'stored_name' => 'contrato-enc-a1.pdf',
            'display_name' => 'Contrato.pdf',
            'original_name' => 'Contrato.pdf',
            'metadata' => [
                'provider_url' => 'https://mmg.whatsapp.net/arquivo.enc',
            ],
        ]);

        Http::fake([
            'https://evolution.example.test/chat/getBase64FromMediaMessage/school-main' => Http::response([
                'base64' => base64_encode($pdfBinary),
            ]),
        ]);

        $response = $this->actingAs($user)
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Length', (string) strlen($pdfBinary));

        $this->assertSame($pdfBinary, $response->streamedContent());
        $this->assertSame($pdfBinary, Storage::disk('local')->get($attachment->storage_path));
        $this->assertSame(strlen($pdfBinary), $attachment->refresh()->file_size);
        $this->assertSame('evolution_base64', $attachment->metadata['recovered_via'] ?? null);
    }

    public function test_attendant_message_renders_dynamic_and_custom_variables_before_sending(): void
    {
        $conversation = $this->createConversation();
        $conversation->organization->forceFill([
            'document' => '12.345.678/0001-99',
            'settings' => [
                'website' => 'https://empresa.example.test',
            ],
        ])->save();
        $conversation->whatsappInstance->forceFill([
            'settings' => [
                'custom_message_variables' => "pix = pix@escola.com.br\nsite = https://escola.example.test",
            ],
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto Cesar',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-message-variables',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Ola {{nome}}, meu nome e {{atendente}}. Pix: {{pix}}. Site: {{site}}. CNPJ: {{cnpj}}.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => '*Augusto Cesar - Secretaria* - Ola Maria Silva, meu nome e Augusto Cesar. Pix: pix@escola.com.br. Site: https://empresa.example.test. CNPJ: 12.345.678/0001-99.',
            'status' => 'sent',
        ]);

        Http::assertSent(function ($request) {
            return $request['text'] === '*Augusto Cesar - Secretaria* - Ola Maria Silva, meu nome e Augusto Cesar. Pix: pix@escola.com.br. Site: https://empresa.example.test. CNPJ: 12.345.678/0001-99.';
        });
    }

    public function test_attendant_message_accepts_canonical_variable_tokens(): void
    {
        $conversation = $this->createConversation();
        $conversation->organization->forceFill([
            'name' => 'Empresa Canonica',
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto Cesar',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-message-canonical',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Organizacao: {{organization_name}}',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => '*Augusto Cesar - Secretaria* - Organizacao: Empresa Canonica',
            'status' => 'sent',
        ]);
    }

    public function test_department_can_hide_attendant_name_in_outbound_messages(): void
    {
        $conversation = $this->createConversation();
        $conversation->currentDepartment->forceFill([
            'show_attendant_name_on_messages' => false,
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto Cesar',
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'evo-message-department-only'],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Mensagem sem nome do atendente.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => '*Secretaria* - Mensagem sem nome do atendente.',
            'status' => 'sent',
        ]);
    }

    public function test_attendant_can_override_department_setting_and_force_name_display(): void
    {
        $conversation = $this->createConversation();
        $conversation->currentDepartment->forceFill([
            'show_attendant_name_on_messages' => false,
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto Cesar',
            'show_attendant_name_on_messages' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'evo-message-override-show'],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Mensagem com sobrescrita do atendente.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => '*Augusto Cesar - Secretaria* - Mensagem com sobrescrita do atendente.',
            'status' => 'sent',
        ]);
    }

    public function test_attendant_can_override_department_setting_and_hide_name(): void
    {
        $conversation = $this->createConversation();
        $conversation->currentDepartment->forceFill([
            'show_attendant_name_on_messages' => true,
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto Cesar',
            'show_attendant_name_on_messages' => false,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'evo-message-override-hide'],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => 'Mensagem sem identificacao pessoal.',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => '*Secretaria* - Mensagem sem identificacao pessoal.',
            'status' => 'sent',
        ]);
    }

    public function test_conversation_show_exposes_message_variable_catalog(): void
    {
        $conversation = $this->createConversation();
        $conversation->whatsappInstance->forceFill([
            'settings' => [
                'custom_message_variables' => 'pix = pix@escola.com.br',
            ],
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Digite / para inserir variáveis.', false)
            ->assertSee('"alias":"nome"', false)
            ->assertSee('"alias":"pix"', false)
            ->assertSee('{{contact_name}}', false)
            ->assertSee('{{pix}}', false);
    }

    public function test_attendant_can_use_manual_whatsapp_template_from_chat(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        $template = MessageTemplate::query()->create([
            'organization_id' => $conversation->organization_id,
            'created_by' => $user->id,
            'name' => 'Solicitar documentos',
            'channel' => MessageTemplate::CHANNEL_WHATSAPP,
            'category' => 'Secretaria',
            'body' => "Ola {{contact_first_name}}, tudo bem?\n\n*Envie os documentos solicitados*.",
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Solicitar documentos')
            ->assertSee('manualMessageTemplates', false);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'evo-template-123',
                ],
            ], 200),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages", [
                'body' => "Ola Maria, tudo bem?\n\n*Envie os documentos solicitados*.",
                'message_template_id' => $template->id,
            ])
            ->assertOk()
            ->assertJsonPath('message.status', 'sent');

        $message = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->firstOrFail();

        $this->assertDatabaseHas('message_template_usages', [
            'message_template_id' => $template->id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'user_id' => $user->id,
            'channel' => MessageTemplate::CHANNEL_WHATSAPP,
            'purpose' => 'manual_chat',
        ]);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.template_used',
        ]);
    }

    public function test_whatsapp_system_template_is_available_in_chat_when_active(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Augusto',
        ]);

        MessageTemplate::query()->create([
            'organization_id' => $conversation->organization_id,
            'created_by' => $user->id,
            'name' => 'Transferencia para departamento',
            'channel' => MessageTemplate::CHANNEL_WHATSAPP,
            'system_key' => 'whatsapp.transfer_department',
            'category' => 'Sistema',
            'body' => 'Seu atendimento foi encaminhado para {{department_name}}.',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Transferencia para departamento')
            ->assertSee('manualMessageTemplates', false);
    }

    public function test_local_mode_keeps_simulated_message_when_instance_is_inactive(): void
    {
        $conversation = $this->createConversation();
        $conversation->whatsappInstance->forceFill(['is_active' => false])->save();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake();

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/messages", [
                'body' => 'Mensagem local sem envio real.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'body' => '*'.$user->name.' - Secretaria* - Mensagem local sem envio real.',
            'status' => 'sent_simulated',
        ]);

        Http::assertNothingSent();
    }

    public function test_evolution_server_failure_marks_message_as_delivery_uncertain(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'message' => 'Instance disconnected',
            ], 503),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/messages", [
                'body' => 'Tentativa com falha.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionMissing('error');

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'body' => '*'.$user->name.' - Secretaria* - Tentativa com falha.',
            'status' => 'sending',
        ]);

        $message = ConversationMessage::query()->where('conversation_id', $conversation->id)->sole();
        $this->assertTrue($message->payload['delivery_uncertain']);
        $this->assertTrue($message->payload['requires_reconciliation']);
    }

    public function test_gateway_timeout_requires_reconciliation_without_automatic_retry(): void
    {
        Queue::fake();

        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response(
                'Gateway Timeout',
                504
            ),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/messages", [
                'body' => 'Mensagem com falha transitoria.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $message = ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('sending', $message->status);
        $this->assertSame(0, $message->payload['auto_retry']['attempts'] ?? 0);
        $this->assertTrue((bool) ($message->payload['delivery_uncertain'] ?? false));
        $this->assertTrue((bool) ($message->payload['requires_reconciliation'] ?? false));
        Queue::assertNotPushed(RetryWhatsappOutboundMessage::class);
    }

    public function test_failed_outbound_message_can_be_retried(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $user->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => '*Admin Geral* - Mensagem para reenviar.',
            'status' => 'failed',
            'payload' => [
                'source' => 'panel',
                'send_error' => ['message' => 'Falha anterior.'],
            ],
            'sent_at' => now()->subMinute(),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'retry-message-123',
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson("/conversations/{$conversation->id}/messages/{$message->id}/retry")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'sent')
            ->assertSee('Mensagem para reenviar.');

        $message->refresh();

        $this->assertSame('sent', $message->status);
        $this->assertSame('retry-message-123', $message->external_message_id);
        $this->assertSame(1, $message->payload['retry_count']);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.retry',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.sent',
        ]);
    }

    public function test_failed_outbound_message_can_be_edited_from_panel(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $user->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Texto antigo',
            'status' => 'failed',
            'payload' => [
                'source' => 'panel',
            ],
            'sent_at' => now(),
        ]);

        $this->actingAs($user)
            ->putJson("/conversations/{$conversation->id}/messages/{$message->id}", [
                'body' => 'Texto corrigido',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message.status', 'failed')
            ->assertSee('Texto corrigido');

        $message->refresh();
        $conversation->refresh();

        $this->assertSame('Texto corrigido', $message->body);
        $this->assertSame('Texto antigo', $message->original_body);
        $this->assertNotNull($message->edited_at);
        $this->assertSame('Texto corrigido', $conversation->last_message);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.edited',
        ]);
    }

    public function test_failed_outbound_message_can_be_removed_from_panel(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $user->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem anterior',
            'status' => 'sent_simulated',
            'payload' => [
                'source' => 'panel',
            ],
            'sent_at' => now()->subMinute(),
            'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $user->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem com falha',
            'status' => 'failed',
            'payload' => [
                'source' => 'panel',
            ],
            'sent_at' => now(),
        ]);

        $conversation->forceFill([
            'last_message' => 'Mensagem com falha',
            'last_message_at' => now(),
        ])->save();

        $this->actingAs($user)
            ->deleteJson("/conversations/{$conversation->id}/messages/{$message->id}")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertSee('Mensagem removida pelo painel.');

        $message->refresh();
        $conversation->refresh();

        $this->assertNull($message->body);
        $this->assertSame('Mensagem com falha', $message->original_body);
        $this->assertNotNull($message->deleted_at);
        $this->assertSame('Mensagem anterior', $conversation->last_message);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'message.deleted',
        ]);
    }

    public function test_sent_message_cannot_be_edited_from_panel(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $user->id,
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem enviada',
            'status' => 'sent',
            'payload' => [
                'source' => 'panel',
            ],
            'sent_at' => now(),
        ]);

        $this->actingAs($user)
            ->putJson("/conversations/{$conversation->id}/messages/{$message->id}", [
                'body' => 'Tentativa invalida',
            ])
            ->assertStatus(422);
    }

    public function test_conversation_can_be_closed_and_reopened_in_local_mode(): void
    {
        $conversation = $this->createConversation();
        $conversation->currentDepartment->forceFill([
            'sla_department_first_response_minutes' => 120,
            'sla_attendant_first_response_minutes' => 120,
            'sla_notify_responsible_after_minutes' => 60,
            'sla_notify_attendant_after_minutes' => 30,
        ])->save();
        $conversation->events()->create([
            'organization_id' => $conversation->organization_id,
            'department_id' => $conversation->current_department_id,
            'event_type' => 'conversation.created',
            'description' => 'Atendimento criado.',
            'created_at' => now()->subMinutes(90),
            'updated_at' => now()->subMinutes(90),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Primeira resposta',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(30),
            'created_at' => now()->subMinutes(30),
            'updated_at' => now()->subMinutes(30),
        ]);
        $conversation->whatsappInstance->forceFill(['is_active' => false])->save();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/close")
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertSame('closed', $conversation->status);
        $this->assertNotNull($conversation->closed_at);
        $this->assertSame($conversation->current_department_id, $conversation->metadata['sla_snapshot']['department_id'] ?? null);
        $this->assertSame('Secretaria', $conversation->metadata['sla_snapshot']['department_name'] ?? null);
        $this->assertSame(120, $conversation->metadata['sla_snapshot']['metrics']['department']['target_minutes'] ?? null);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/reopen")
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertSame('waiting', $conversation->status);
        $this->assertNull($conversation->closed_at);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.closed',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'body' => "✅ *Atendimento encerrado*\n\nSe precisar de algo mais, envie uma nova mensagem.",
            'status' => 'sent_simulated',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.closed_message.sent',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.reopened',
        ]);
    }

    public function test_closing_conversation_sends_real_closing_message_when_instance_is_active(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => [
                    'id' => 'closing-message-123',
                ],
            ], 201),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/close")
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'body' => "✅ *Atendimento encerrado*\n\nSe precisar de algo mais, envie uma nova mensagem.",
            'status' => 'sent',
            'external_message_id' => 'closing-message-123',
        ]);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.closed_message.sent',
        ]);

        Http::assertSent(function ($request) {
            return $request->url() === 'https://evolution.example.test/message/sendText/school-main'
                && $request->hasHeader('apikey', 'secret')
                && $request['number'] === '5511999999999'
                && $request['text'] === "✅ *Atendimento encerrado*\n\nSe precisar de algo mais, envie uma nova mensagem.";
        });
    }

    public function test_authenticated_attendant_sees_assigned_conversation_in_mine_filter(): void
    {
        $conversation = $this->createConversation();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);
        $conversation->currentDepartment->users()->attach($attendant->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        $this->actingAs($attendant)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertSame($attendant->id, $conversation->refresh()->assigned_user_id);

        $this->actingAs($attendant)
            ->get('/conversations?filter=mine')
            ->assertOk()
            ->assertSee('Maria Silva')
            ->assertSee('Meus');
    }

    public function test_assigning_the_same_conversation_twice_is_idempotent(): void
    {
        $conversation = $this->createConversation();
        $attendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Atendente responsavel',
        ]);

        $this->actingAs($attendant)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionHas('success', 'Atendimento assumido com sucesso.');

        $this->actingAs($attendant)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionHas('success', 'Este atendimento já está sob sua responsabilidade.');

        $this->assertSame($attendant->id, $conversation->refresh()->assigned_user_id);
        $this->assertSame(1, $conversation->events()->where('event_type', 'conversation.assigned')->count());
    }

    public function test_assigning_a_conversation_taken_by_another_attendant_returns_a_warning(): void
    {
        $conversation = $this->createConversation();
        $firstAttendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Primeiro atendente',
        ]);
        $secondAttendant = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Segundo atendente',
        ]);

        $this->actingAs($firstAttendant)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->actingAs($secondAttendant)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionHas(
                'warning',
                'Este atendimento já foi assumido por Primeiro atendente. A tela foi atualizada.'
            );

        $this->assertSame($firstAttendant->id, $conversation->refresh()->assigned_user_id);
        $this->assertSame(1, $conversation->events()->where('event_type', 'conversation.assigned')->count());
    }

    public function test_viewer_still_cannot_assign_an_available_conversation(): void
    {
        $conversation = $this->createConversation();
        $viewer = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_VIEWER,
        ]);
        $conversation->currentDepartment->users()->attach($viewer->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'viewer',
            'is_active' => true,
        ]);

        $this->actingAs($viewer)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertForbidden();

        $this->assertNull($conversation->refresh()->assigned_user_id);
        $this->assertSame(0, $conversation->events()->where('event_type', 'conversation.assigned')->count());
    }

    public function test_contact_can_be_updated_from_conversation_screen_even_when_conversation_is_closed(): void
    {
        $conversation = $this->createConversation();
        $conversation->forceFill([
            'status' => 'closed',
            'closed_at' => now(),
        ])->save();

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Editar contato');

        $this->actingAs($user)
            ->put("/conversations/{$conversation->id}/contact", [
                'name' => 'Maria Silva Atualizada',
                'phone' => '5511999999999',
                'email' => 'maria@example.test',
                'document' => '12345678900',
                'contact_type' => 'parent',
                'relationship' => 'mae',
                'notes' => 'Contato atualizado pela tela do atendimento.',
                'student_ids' => [],
                'new_students' => '',
                'classroom_ids' => [],
                'new_classrooms' => '',
                'tag_ids' => [],
                'new_tags' => '',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertDatabaseHas('contacts', [
            'id' => $conversation->contact_id,
            'name' => 'Maria Silva Atualizada',
            'email' => 'maria@example.test',
            'contact_type' => 'parent',
            'relationship' => 'mae',
        ]);
    }

    public function test_inbound_audio_is_queued_and_transcribed_with_openai(): void
    {
        Storage::fake('local');
        Queue::fake();
        config()->set('services.openai.transcription_enabled', true);
        config()->set('services.openai.transcription_automatic', false);
        config()->set('services.openai.transcription_queue', 'transcriptions');
        config()->set('services.openai.api_key', 'test-key');
        config()->set('services.openai.transcription_model', 'gpt-4o-mini-transcribe');
        config()->set('services.openai.transcription_language', 'pt');

        $conversation = $this->createConversation();
        $license = OrganizationLicense::query()->create([
            'organization_id' => $conversation->organization_id,
            'erpro_tenant_id' => 'test-tenant-audio',
            'deployment_type' => 'saas_multitenant',
            'credentials' => [],
            'status' => 'active',
            'snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true], 'modules' => ['conversations']],
            'last_validated_at' => now(),
            'valid_until' => now()->addDay(),
        ]);
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'audio',
            'body' => 'Audio recebido.',
            'media_mime_type' => 'audio/ogg; codecs=opus',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $audio = 'fake-ogg-audio-content';
        Storage::disk('local')->put('whatsapp-attachments/test/audio.ogg', $audio);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'audio',
            'mime_type' => 'audio/ogg; codecs=opus',
            'file_size' => strlen($audio),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/test/audio.ogg',
            'stored_name' => 'audio.ogg',
            'display_name' => 'Audio do responsavel.ogg',
        ]);

        config()->set('mobile.pilot_organization_ids', [$conversation->organization_id]);
        app(ConversationAttachmentService::class)->captureInboundAttachment($message);

        Queue::assertNotPushed(ProcessConversationAudioTranscription::class);

        config()->set('services.openai.transcription_automatic', true);
        app(ConversationAttachmentService::class)->captureInboundAttachment($message);

        Queue::assertNotPushed(ProcessConversationAudioTranscription::class);

        $license->forceFill([
            'snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true, 'audio_transcription' => true],
                'modules' => ['conversations', 'audio_transcription']],
        ])->save();
        config()->set('services.openai.transcription_automatic', false);
        app(ConversationAttachmentService::class)->captureInboundAttachment($message);

        Queue::assertPushed(
            ProcessConversationAudioTranscription::class,
            fn (ProcessConversationAudioTranscription $job) => $job->attachmentId === $attachment->id
                && $job->queue === 'transcriptions'
        );

        Http::fake([
            'https://api.openai.com/v1/audio/transcriptions' => Http::response([
                'text' => 'Gostaria de confirmar a matricula da Maria.',
                'language' => 'pt',
                'duration' => 8.5,
                'usage' => [
                    'input_tokens' => 100,
                    'output_tokens' => 12,
                    'total_tokens' => 112,
                ],
            ]),
        ]);

        $result = app(ConversationAudioTranscriptionService::class)->process($attachment);

        $this->assertSame(ConversationAttachmentTranscription::STATUS_COMPLETED, $result->status);
        $this->assertSame('Gostaria de confirmar a matricula da Maria.', $result->transcript);
        $this->assertSame('gostaria de confirmar a matricula da maria.', $result->searchable_text);
        $this->assertDatabaseHas('api_usage_logs', [
            'conversation_id' => $conversation->id,
            'feature' => 'audio_transcription',
            'model' => 'gpt-4o-mini-transcribe',
            'total_tokens' => 112,
        ]);

        $license->forceFill([
            'snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true], 'modules' => ['conversations']],
        ])->save();
        $unlicensedAttachment = $attachment->replicate();
        $unlicensedAttachment->storage_path = 'whatsapp-attachments/test/unlicensed-audio.ogg';
        $unlicensedAttachment->save();
        Storage::disk('local')->put($unlicensedAttachment->storage_path, $audio);
        $skipped = app(ConversationAudioTranscriptionService::class)->process($unlicensedAttachment);
        $this->assertSame(ConversationAttachmentTranscription::STATUS_SKIPPED, $skipped->status);
        Http::assertSentCount(1);
    }

    public function test_audio_transcription_is_rendered_and_searchable(): void
    {
        config()->set('services.openai.sales_analysis_enabled', false);

        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'audio',
            'body' => 'Audio recebido.',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'audio',
            'mime_type' => 'audio/ogg',
            'file_size' => 100,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/test/searchable.ogg',
            'stored_name' => 'searchable.ogg',
            'display_name' => 'Recado.ogg',
        ]);
        ConversationAttachmentTranscription::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'conversation_attachment_id' => $attachment->id,
            'provider' => 'openai',
            'model' => 'gpt-4o-mini-transcribe',
            'status' => ConversationAttachmentTranscription::STATUS_COMPLETED,
            'transcript' => 'Preciso da segunda via do boleto escolar.',
            'searchable_text' => 'preciso da segunda via do boleto escolar.',
            'language' => 'pt',
            'processed_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $this->actingAs($user)
            ->get("/conversations/{$conversation->id}")
            ->assertOk()
            ->assertSee('Ver transcricao')
            ->assertSee('Preciso da segunda via do boleto escolar.');

        $this->actingAs($user)
            ->get('/admin/conversation-context-search?context=segunda+via+boleto')
            ->assertOk()
            ->assertSee('Transcricao de audio')
            ->assertSee('Preciso da segunda via do boleto escolar.');
    }

    public function test_admin_can_queue_transcription_for_specific_audio_from_old_conversation(): void
    {
        Queue::fake();
        config()->set('services.openai.transcription_enabled', true);
        config()->set('services.openai.transcription_queue', 'transcriptions');
        config()->set('services.openai.api_key', 'test-key');

        $conversation = $this->createConversation();
        $conversation->organization()->update(['plan' => 'pro']);
        $conversation->forceFill([
            'status' => 'closed',
            'closed_at' => now()->subMonth(),
        ])->save();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'audio',
            'body' => 'Audio antigo.',
            'status' => 'received',
            'received_at' => now()->subMonth(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'audio',
            'mime_type' => 'audio/ogg; codecs=opus',
            'file_size' => 500,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/test/old-audio.ogg',
            'stored_name' => 'old-audio.ogg',
            'display_name' => 'Audio antigo.ogg',
        ]);
        $admin = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);

        $license = OrganizationLicense::query()->create([
            'organization_id' => $conversation->organization_id,
            'erpro_tenant_id' => 'test-tenant',
            'deployment_type' => 'saas_multitenant',
            'credentials' => [],
            'status' => 'active',
            'snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true], 'modules' => ['conversations']],
            'last_validated_at' => now(),
            'valid_until' => now()->addDay(),
        ]);
        $this->actingAs($admin)
            ->post(route('conversations.attachments.transcription.store', [$conversation, $attachment]))
            ->assertForbidden();
        Queue::assertNotPushed(ProcessConversationAudioTranscription::class);
        $this->assertDatabaseCount('conversation_attachment_transcriptions', 0);

        $license->forceFill([
            'snapshot' => ['valid' => true, 'entitlements' => ['conversations' => true, 'audio_transcription' => true],
                'modules' => ['conversations', 'audio_transcription']],
        ])->save();
        $admin->unsetRelation('organization');

        $this->actingAs($admin)
            ->get(route('conversations.show', $conversation))
            ->assertOk()
            ->assertSee('Transcrever audio');

        $this->actingAs($admin)
            ->post(route('conversations.attachments.transcription.store', [$conversation, $attachment]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Áudio enviado para transcrição. O texto aparecerá abaixo do áudio quando estiver pronto.');

        $this->assertDatabaseHas('conversation_attachment_transcriptions', [
            'conversation_attachment_id' => $attachment->id,
            'status' => ConversationAttachmentTranscription::STATUS_PENDING,
        ]);
        Queue::assertPushed(
            ProcessConversationAudioTranscription::class,
            fn (ProcessConversationAudioTranscription $job) => $job->attachmentId === $attachment->id
                && $job->force === true
                && $job->queue === 'transcriptions'
        );

        $this->actingAs($admin)
            ->post(route('conversations.attachments.transcription.store', [$conversation, $attachment]))
            ->assertRedirect()
            ->assertSessionHas('info', 'Este áudio já está na fila de transcrição. Aguarde alguns instantes.');

        Queue::assertPushed(ProcessConversationAudioTranscription::class, 1);

        ConversationAttachmentTranscription::query()
            ->where('conversation_attachment_id', $attachment->id)
            ->update([
                'status' => ConversationAttachmentTranscription::STATUS_PENDING,
                'updated_at' => now()->subMinutes(10),
            ]);

        $this->actingAs($admin)
            ->post(route('conversations.attachments.transcription.store', [$conversation, $attachment]))
            ->assertRedirect()
            ->assertSessionHas('success', 'Áudio enviado para transcrição. O texto aparecerá abaixo do áudio quando estiver pronto.');

        Queue::assertPushed(ProcessConversationAudioTranscription::class, 2);
    }

    private function enableLegacyFeature(Conversation $conversation, string $feature): void
    {
        $organization = $conversation->organization;
        $settings = $organization->settings ?? [];
        $settings['feature_overrides'][$feature] = true;
        $organization->forceFill(['settings' => $settings])->save();
    }

    public function test_inbound_data_uri_media_uses_real_mime_extension_and_is_idempotent(): void
    {
        Storage::fake('local');
        Http::fake();
        $conversation = $this->createConversation();
        $service = app(ConversationAttachmentService::class);
        $cases = [
            ['image', 'image/jpeg', 'jpg'],
            ['image', 'image/png', 'png'],
            ['document', 'application/pdf', 'pdf'],
            ['audio', 'audio/ogg; codecs=opus', 'ogg'],
            ['audio', 'audio/mpeg', 'mp3'],
            ['audio', 'audio/mp4', 'm4a'],
            ['video', 'video/mp4', 'mp4'],
        ];
        foreach ($cases as [$type, $mime, $extension]) {
            $message = $this->inboundMediaFixture($conversation, $type, $mime, 'arquivo.mp3');
            $message->update(['media_url' => " \nDATA:".$mime.';base64,'.chunk_split(base64_encode('binary-'.$mime), 8, "\n")]);
            $attachment = $service->captureInboundAttachment($message);
            $duplicate = $service->captureInboundAttachment($message);
            $this->assertSame($attachment->id, $duplicate->id);
            $this->assertSame($mime, $attachment->mime_type);
            $this->assertSame(strlen('binary-'.$mime), $attachment->file_size);
            $this->assertStringEndsWith('.'.$extension, $attachment->stored_name);
            $this->assertSame('arquivo.'.$extension, $attachment->display_name);
            $this->assertSame('binary-'.$mime, Storage::disk('local')->get($attachment->storage_path));
            $this->assertNull($attachment->metadata['provider_url']);
        }
        $this->assertSame(count($cases), $conversation->attachments()->count());
        Http::assertNothingSent();
    }

    public function test_malformed_data_uris_are_rejected_without_http_requests_or_records(): void
    {
        Storage::fake('local');
        Http::fake();
        $conversation = $this->createConversation();
        foreach (['data:audio/ogg;base64', 'data:audio/ogg,hello', 'data:audio/ogg;base64,@@@', 'data:audio/ogg;base64,'] as $uri) {
            $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
            $message->update(['media_url' => $uri]);
            try {
                app(ConversationAttachmentService::class)->captureInboundAttachment($message);
                $this->fail('Malformed Data URI was accepted.');
            } catch (\RuntimeException) {
                $this->assertSame(0, $message->attachments()->count());
            }
        }
        Http::assertNothingSent();
    }

    public function test_capture_job_is_tenant_scoped_and_duplicate_jobs_do_not_duplicate_attachment(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg; codecs=opus');
        $other = $this->createConversation();
        $service = app(ConversationAttachmentService::class);
        $tenants = app(TenantContext::class);
        (new CaptureInboundConversationAttachment($message->id, $other->organization_id))->handle($service, $tenants);
        $this->assertSame(0, $message->attachments()->count());
        $job = new CaptureInboundConversationAttachment($message->id, $conversation->organization_id);
        $job->handle($service, $tenants);
        $job->handle($service, $tenants);
        $this->assertSame(1, $message->attachments()->count());
        $this->assertFalse($tenants->hasTenant());
    }

    public function test_capture_is_queued_after_commit_on_the_existing_background_queue(): void
    {
        Queue::fake();
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
        app(ConversationAttachmentService::class)->queueInboundCapture($message);
        Queue::assertPushed(CaptureInboundConversationAttachment::class, fn ($job) => $job->messageId === $message->id && $job->organizationId === $conversation->organization_id
            && $job->queue === 'default' && $job->afterCommit === true
        );
    }

    public function test_configured_upload_limit_is_used_by_the_controller_service_and_summary(): void
    {
        Storage::fake('local');
        config(['attachments.max_mb' => ['image' => 1, 'document' => 1, 'audio' => 1, 'video' => 1]]);
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $service = app(ConversationAttachmentService::class);
        $this->assertSame(1024, $service->maximumUploadKilobytes());
        $this->assertStringContainsString('ate 1 MB', $service->rulesSummary());
        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachment' => UploadedFile::fake()->create('grande.pdf', 1025, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->assertSame(0, $conversation->attachments()->count());
    }

    public function test_inbound_data_uri_cannot_bypass_size_limit_using_provider_file_length(): void
    {
        Storage::fake('local');
        config(['attachments.max_mb.audio' => 1]);
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
        $message->update(['media_url' => 'data:audio/ogg;base64,'.base64_encode(str_repeat('a', 1024 * 1024 + 1))]);
        $this->expectException(ValidationException::class);
        app(ConversationAttachmentService::class)->captureInboundAttachment($message);
    }

    public function test_attachment_capture_can_retry_a_failed_download_without_partial_records(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
        $message->update(['media_url' => 'https://media.example.test/retry.ogg']);
        Http::fake(['https://media.example.test/retry.ogg' => Http::sequence()->push('', 503)->push('OggS-audio', 200)]);
        $job = new CaptureInboundConversationAttachment($message->id, $conversation->organization_id);
        $service = app(ConversationAttachmentService::class);
        $tenants = app(TenantContext::class);
        try {
            $job->handle($service, $tenants);
            $this->fail('First download should fail.');
        } catch (\RuntimeException) {
            $this->assertSame(0, $message->attachments()->count());
        }
        $job->handle($service, $tenants);
        $this->assertSame(1, $message->attachments()->count());
        $this->assertSame('OggS-audio', Storage::disk('local')->get($message->attachments()->first()->storage_path));
    }

    public function test_private_audio_serves_range_requests_for_playback(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
        $message->update(['media_url' => 'data:audio/ogg;base64,'.base64_encode('OggSabcdef')]);
        $attachment = app(ConversationAttachmentService::class)->captureInboundAttachment($message);
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($user)->withHeader('Range', 'bytes=0-3')
            ->get(route('conversations.attachments.show', [$conversation, $attachment]))
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-3/10')->assertHeader('Accept-Ranges', 'bytes');
    }

    public function test_conversation_gallery_filters_paginates_and_respects_tenant_and_department(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ATTENDANT]);
        $conversation->currentDepartment->users()->attach($user->id, [
            'organization_id' => $conversation->organization_id, 'role' => 'attendant', 'is_active' => true,
        ]);
        $service = app(ConversationAttachmentService::class);
        foreach (range(1, 13) as $index) {
            $service->captureInboundAttachment($this->inboundMediaFixture($conversation, 'document', 'application/pdf', 'doc-'.$index.'.pdf'));
        }
        $hiddenDepartment = Department::create(['organization_id' => $conversation->organization_id, 'name' => 'Restrito', 'slug' => 'restrito', 'is_active' => true]);
        $hidden = $this->inboundMediaFixture($conversation, 'document', 'application/pdf', 'arquivo-restrito.pdf');
        $hidden->update(['department_id' => $hiddenDepartment->id]);
        $service->captureInboundAttachment($hidden);
        $service->captureInboundAttachment($this->inboundMediaFixture($conversation, 'audio', 'audio/ogg', 'voz.ogg'));
        $other = $this->createConversation();
        $url = route('conversations.attachments.gallery', $conversation);
        $response = $this->actingAs($user)->getJson($url.'?media_type=document')->assertOk();
        $html = $response->json('html');
        $this->assertStringContainsString('Página 1 de 2', $html);
        $this->assertStringNotContainsString('arquivo-restrito.pdf', $html);
        $this->assertStringNotContainsString('voz.ogg', $html);
        $this->assertStringContainsString('doc-1.pdf', $this->getJson($url.'?media_type=document&page=2')->assertOk()->json('html'));
        $this->getJson(route('conversations.attachments.gallery', $other))->assertForbidden();
        $this->getJson($url.'?media_type=invalid')->assertUnprocessable();
        $this->get(route('conversations.show', $conversation).'?message_id='.$hidden->id)->assertNotFound();
    }

    public function test_gallery_renders_full_transcript_and_escapes_content(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation();
        $message = $this->inboundMediaFixture($conversation, 'audio', 'audio/ogg');
        $attachment = app(ConversationAttachmentService::class)->captureInboundAttachment($message);
        $text = str_repeat('Conteúdo integral. ', 300).'FINAL <script>alert(1)</script>';
        $attachment->transcription()->create([
            'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id, 'provider' => 'openai', 'status' => 'completed', 'transcript' => $text,
        ]);
        $html = view('conversations.attachments.partials.gallery-page', [
            'attachments' => $conversation->attachments()->with('transcription')->paginate(12),
            'showTranscriptions' => true, 'showOcr' => false,
        ])->render();
        $this->assertStringContainsString(e($text), $html);
        $this->assertStringNotContainsString('<script>', $html);
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $this->actingAs($user)->get(route('conversations.show', $conversation))->assertOk()->assertSee($text);
    }

    public function test_attachment_message_link_can_load_an_old_visible_message(): void
    {
        $conversation = $this->createConversation();
        $user = User::factory()->create(['organization_id' => $conversation->organization_id, 'role' => User::ROLE_ADMIN]);
        $first = $this->inboundMediaFixture($conversation, 'document', 'application/pdf');
        foreach (range(1, 55) as $index) {
            $this->inboundMediaFixture($conversation, 'document', 'application/pdf');
        }
        $this->actingAs($user)->get(route('conversations.show', $conversation).'?message_id='.$first->id)
            ->assertOk()->assertViewHas('visibleMessages', fn ($messages) => $messages->contains('id', $first->id));
    }

    private function inboundMediaFixture(Conversation $conversation, string $type, string $mime, ?string $name = null): ConversationMessage
    {
        return ConversationMessage::create([
            'organization_id' => $conversation->organization_id, 'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id, 'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound', 'sender_type' => 'contact', 'contact_phone' => $conversation->contact->phone,
            'message_type' => $type, 'status' => 'received', 'media_mime_type' => $mime,
            'media_url' => 'data:'.$mime.';base64,'.base64_encode('media-content'),
            'payload' => ['data' => ['mimetype' => $mime, 'fileName' => $name, 'fileLength' => 1]],
        ]);
    }

    public function test_r2_temporary_url_is_created_only_after_tenant_and_department_acl(): void
    {
        $conversation = $this->createConversation();
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'status' => 'received',
            'received_at' => now(),
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 32,
            'storage_disk' => 'r2',
            'storage_path' => 'organizations/opaque/attachments/2026/09/item.pdf',
            'stored_name' => 'item.pdf',
            'display_name' => 'Documento.pdf',
        ]);

        $otherOrganization = Organization::query()->create(['name' => 'Other tenant']);
        $otherTenantUser = User::factory()->create([
            'organization_id' => $otherOrganization->id,
            'role' => User::ROLE_ADMIN,
        ]);
        $storage = \Mockery::mock(AttachmentStorageService::class);
        $storage->shouldNotReceive('exists');
        $storage->shouldNotReceive('temporaryUrl');
        app()->instance(AttachmentStorageService::class, $storage);
        $request = Request::create('/attachment-test');
        $request->setUserResolver(fn () => $otherTenantUser);
        try {
            app(ConversationAttachmentController::class)->show($request, $conversation, $attachment);
            $this->fail('A different tenant must not reach the R2 object.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);
        $storage = \Mockery::mock(AttachmentStorageService::class);
        $pdf = "%PDF-1.4\n%%EOF";
        $storage->shouldReceive('exists')->twice()->with($attachment)->andReturnTrue();
        $storage->shouldReceive('get')->once()->with($attachment)->andReturn($pdf);
        $storage->shouldReceive('usesPresignedDelivery')->once()->with($attachment)->andReturnTrue();
        $storage->shouldReceive('temporaryUrl')->once()->with(
            $attachment,
            \Mockery::type(\DateTimeInterface::class),
            \Mockery::on(fn (array $options): bool => ($options['ResponseContentType'] ?? null) === 'application/pdf')
        )->andReturn('https://r2.example.test/private-object?signature=fake');
        app()->instance(AttachmentStorageService::class, $storage);

        $request = Request::create('/attachment-test');
        $request->setUserResolver(fn () => $user);
        $response = app(ConversationAttachmentController::class)
            ->show($request, $conversation, $attachment);
        $this->assertSame(302, $response->getStatusCode(), json_encode([
            'class' => $response::class,
            'headers' => $response->headers->all(),
        ]));
        $this->assertSame('https://r2.example.test/private-object?signature=fake', $response->getTargetUrl());
    }

    private function createConversation(): Conversation
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'settings' => ['feature_entitlements' => ['school' => true]],
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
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
            'name' => 'Maria Silva',
            'phone' => '5511999999999',
            'contact_type' => 'parent',
        ]);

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
