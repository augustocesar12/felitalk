<?php

namespace Tests\Feature;

use App\Mail\RenderedTemplateMail;
use App\Models\ApiUsageLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationAttachmentTranscription;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DepartmentBusinessHour;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\DepartmentHierarchyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConversationTransferTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_transfer_conversation_to_another_department_and_clear_assignee(): void
    {
        [$conversation, $secretaria, $coordenacao, $admin, $assignedUser] = $this->createTransferScenario();

        $conversation->forceFill([
            'assigned_user_id' => $assignedUser->id,
            'assigned_at' => now(),
            'status' => 'open',
        ])->save();

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
                'reason' => 'Encaminhado para analise pedagogica.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertSame($coordenacao->id, $conversation->current_department_id);
        $this->assertNull($conversation->assigned_user_id);
        $this->assertNull($conversation->assigned_at);
        $this->assertSame('waiting', $conversation->status);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_department',
            'from_department_id' => $secretaria->id,
            'to_department_id' => $coordenacao->id,
            'from_user_id' => $assignedUser->id,
            'to_user_id' => null,
        ]);
    }

    public function test_admin_can_transfer_conversation_to_attendant_in_current_department(): void
    {
        [$conversation, $secretaria, , $admin, , $targetUser] = $this->createTransferScenario();

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
                'reason' => 'Transferido para continuidade do atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertSame($secretaria->id, $conversation->current_department_id);
        $this->assertSame($targetUser->id, $conversation->assigned_user_id);
        $this->assertNotNull($conversation->assigned_at);
        $this->assertSame('open', $conversation->status);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_user',
            'from_department_id' => $secretaria->id,
            'to_department_id' => $secretaria->id,
            'to_user_id' => $targetUser->id,
        ]);
    }

    public function test_user_transfer_without_optional_reason_records_default_description(): void
    {
        [$conversation, , , $admin, , $targetUser] = $this->createTransferScenario();
        Http::fake();

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $this->assertSame($targetUser->id, $conversation->fresh()->assigned_user_id);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_user',
            'description' => 'Atendimento transferido para outro atendente.',
        ]);
    }

    public function test_transfer_user_rejects_attendant_outside_current_department(): void
    {
        [$conversation, , , $admin, , , $outsideUser] = $this->createTransferScenario();

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $outsideUser->id,
            ])
            ->assertStatus(422);

        $this->assertNull($conversation->refresh()->assigned_user_id);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_user',
            'to_user_id' => $outsideUser->id,
        ]);
    }

    public function test_admin_can_assign_conversation_to_self_without_department_membership(): void
    {
        [$conversation, $secretaria, , $admin] = $this->createTransferScenario();

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $admin->id,
                'reason' => 'Vou assumir este atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionHas('success', 'Atendimento atribuido a voce.');

        $conversation->refresh();

        $this->assertSame($secretaria->id, $conversation->current_department_id);
        $this->assertSame($admin->id, $conversation->assigned_user_id);
        $this->assertSame('open', $conversation->status);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_user',
            'to_user_id' => $admin->id,
        ]);
    }

    public function test_attendant_can_transfer_unassigned_conversation_in_own_department(): void
    {
        [$conversation, , $coordenacao, , $assignedUser] = $this->createTransferScenario();

        $this->actingAs($assignedUser)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
                'reason' => 'Encaminhado para coordenacao.',
            ])
            ->assertRedirect('/conversations');

        $conversation->refresh();

        $this->assertSame($coordenacao->id, $conversation->current_department_id);
        $this->assertNull($conversation->assigned_user_id);
        $this->assertNull($conversation->assigned_at);
        $this->assertSame('waiting', $conversation->status);
    }

    public function test_department_transfer_notifies_responsible_users_via_whatsapp_when_department_is_open(): void
    {
        [$conversation, $secretaria, $coordenacao, $admin, $assignedUser, $targetUser, $outsideUser, $responsibleUser] = $this->createTransferScenario();

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Preciso de ajuda com a matricula do meu filho.',
            'status' => 'read',
            'received_at' => now()->subMinutes(5),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $assignedUser->id,
            'message_type' => 'text',
            'body' => 'Estou verificando a turma correta para encaminhar voce.',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(3),
        ]);

        foreach (range(0, 6) as $day) {
            DepartmentBusinessHour::query()->create([
                'organization_id' => $conversation->organization_id,
                'department_id' => $coordenacao->id,
                'day_of_week' => $day,
                'opens_at' => '00:00',
                'closes_at' => '23:59',
                'is_closed' => false,
            ]);
        }

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-department-001'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
                'reason' => 'Encaminhado para analise pedagogica.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        Http::assertSentCount(1);

        $recorded = Http::recorded();
        $request = $recorded->first()[0];

        $this->assertSame('https://evolution.example.test/message/sendText/school-main', $request->url());
        $this->assertSame($responsibleUser->phone, $request['number']);
        $this->assertStringContainsString('Encaminhado para analise pedagogica.', $request['text']);
        $this->assertStringContainsString('Resumo do atendimento:', $request['text']);
        $this->assertStringContainsString('Pessoa atendida: Preciso de ajuda com a matricula do meu filho.', $request['text']);
        $this->assertStringContainsString('Atendente: Estou verificando a turma correta para encaminhar voce.', $request['text']);
        $this->assertStringContainsString('Abrir atendimento:', $request['text']);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transfer_notification.sent',
        ]);
    }

    public function test_user_transfer_notifies_selected_attendant_via_whatsapp(): void
    {
        [$conversation, $secretaria, $coordenacao, $admin, $assignedUser, $targetUser] = $this->createTransferScenario();
        $conversation->forceFill([
            'last_message' => 'Atendimento em andamento com retorno recente.',
            'ai_summary' => 'Cliente precisa de retorno sobre matricula e documentos pendentes.',
        ])->save();

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Quais documentos faltam para concluir?',
            'status' => 'read',
            'received_at' => now()->subMinutes(4),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Tambem preciso confirmar a turma correta.',
            'status' => 'read',
            'received_at' => now()->subMinutes(3),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Enviei o comprovante e aguardo retorno.',
            'status' => 'read',
            'received_at' => now()->subMinutes(2),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-user-001'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
                'reason' => 'Transferido para continuidade do atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        Http::assertSentCount(1);

        $recorded = Http::recorded();
        $request = $recorded->first()[0];

        $this->assertSame('https://evolution.example.test/message/sendText/school-main', $request->url());
        $this->assertSame($targetUser->phone, $request['number']);
        $this->assertStringContainsString('transferido para '.mb_strtolower($targetUser->name), mb_strtolower($request['text']));
        $this->assertStringContainsString($targetUser->name, $request['text']);
        $this->assertStringContainsString('Resumo do atendimento:', $request['text']);
        $this->assertStringContainsString('Cliente precisa de retorno sobre matricula e documentos pendentes.', $request['text']);
        $this->assertStringNotContainsString('Quais documentos faltam para concluir?', $request['text']);
        $this->assertStringNotContainsString('Tambem preciso confirmar a turma correta.', $request['text']);
        $this->assertStringNotContainsString('Enviei o comprovante e aguardo retorno.', $request['text']);
        $this->assertStringNotContainsString('Atendimento em andamento com retorno recente.', $request['text']);
    }

    public function test_user_transfer_forwards_current_conversation_attachments_via_whatsapp(): void
    {
        Storage::fake('local');

        [$conversation, $secretaria, , $admin, , $targetUser] = $this->createTransferScenario();

        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'document',
            'body' => 'Segue o laudo solicitado.',
            'status' => 'read',
            'received_at' => now()->subMinutes(2),
        ]);

        Storage::disk('local')->put('whatsapp-attachments/teste/laudo-aluno.pdf', 'conteudo-pdf-transferencia');

        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => strlen('conteudo-pdf-transferencia'),
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/laudo-aluno.pdf',
            'stored_name' => 'laudo-aluno-001.pdf',
            'display_name' => 'Laudo Aluno.pdf',
            'original_name' => 'Laudo Aluno.pdf',
            'metadata' => [],
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-user-attachment-001'],
            ]),
            'https://evolution.example.test/message/sendMedia/school-main' => Http::response([
                'key' => ['id' => 'notify-user-attachment-media-001'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
                'reason' => 'Transferido com anexo para continuidade do atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        Http::assertSentCount(2);

        $recorded = Http::recorded();
        $textRequest = $recorded[0][0];
        $mediaRequest = $recorded[1][0];

        $this->assertSame('https://evolution.example.test/message/sendText/school-main', $textRequest->url());
        $this->assertStringContainsString('Anexos do atendimento: Laudo Aluno.pdf', $textRequest['text']);

        $this->assertSame('https://evolution.example.test/message/sendMedia/school-main', $mediaRequest->url());
        $this->assertSame($targetUser->phone, $mediaRequest['number']);
        $this->assertSame('document', $mediaRequest['mediatype']);
        $this->assertSame('Laudo Aluno.pdf', $mediaRequest['fileName']);
        $this->assertStringContainsString('Anexo do atendimento: Laudo Aluno.pdf', (string) $mediaRequest['caption']);
        $this->assertStringContainsString('Segue o laudo solicitado.', (string) $mediaRequest['caption']);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transfer_notification.attachment_sent',
        ]);

        $this->assertSame(1, ConversationAttachment::query()->where('conversation_id', $conversation->id)->count());
        $this->assertDatabaseHas('conversation_attachments', [
            'id' => $attachment->id,
            'conversation_message_id' => $message->id,
            'storage_path' => 'whatsapp-attachments/teste/laudo-aluno.pdf',
        ]);
    }

    public function test_transfer_generates_ai_summary_only_from_active_conversation_and_logs_api_usage(): void
    {
        config()->set('services.openai.api_key', 'openai-test-key');
        config()->set('services.openai.model', 'gpt-5-nano');

        [$conversation, $secretaria, , $admin, $assignedUser, $targetUser] = $this->createTransferScenario();
        $conversation->whatsappInstance->update([
            'settings' => array_merge($conversation->whatsappInstance->settings ?? [], [
                'ai_summary_enabled' => true,
                'ai_summary_trigger' => 'on_transfer',
                'ai_summary_model' => 'gpt-5-nano',
            ]),
        ]);

        $oldConversation = Conversation::query()->create([
            'organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'contact_id' => $conversation->contact_id,
            'current_department_id' => $secretaria->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Mensagem antiga que nao pode entrar no resumo.',
            'closed_at' => now()->subDay(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $oldConversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Atendimento antigo sobre historico escolar.',
            'status' => 'read',
            'received_at' => now()->subDay(),
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Meu login do portal nao entra.',
            'status' => 'read',
            'received_at' => now()->subMinutes(6),
        ]);
        $attachmentMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'document',
            'body' => '',
            'status' => 'read',
            'received_at' => now()->subMinutes(5),
        ]);
        ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $attachmentMessage->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 100,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/comprovante-portal.pdf',
            'stored_name' => 'comprovante-portal.pdf',
            'display_name' => 'Comprovante Portal.pdf',
            'original_name' => 'Comprovante Portal.pdf',
            'metadata' => [],
        ]);
        $audioMessage = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'audio',
            'body' => '',
            'status' => 'read',
            'received_at' => now()->subMinutes(4),
        ]);
        $audioAttachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $audioMessage->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'audio',
            'mime_type' => 'audio/ogg',
            'file_size' => 100,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/audio.ogg',
            'stored_name' => 'audio.ogg',
            'display_name' => 'audio.ogg',
            'original_name' => 'audio.ogg',
            'metadata' => [],
        ]);
        ConversationAttachmentTranscription::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $audioMessage->id,
            'conversation_attachment_id' => $audioAttachment->id,
            'provider' => 'openai',
            'status' => ConversationAttachmentTranscription::STATUS_COMPLETED,
            'transcript' => 'O portal informa senha incorreta e preciso redefinir o acesso antes da matrícula.',
            'processed_at' => now(),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'sender_user_id' => $assignedUser->id,
            'message_type' => 'text',
            'body' => 'Estou validando seu acesso e vou encaminhar para continuidade.',
            'status' => 'sent_simulated',
            'sent_at' => now()->subMinutes(4),
            'payload' => ['source' => 'panel'],
        ]);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response([
                'model' => 'gpt-5-nano',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => "Resumo: A pessoa não consegue acessar o portal porque a senha é recusada; precisa redefinir o acesso antes de concluir a matrícula.\nPróximo passo: orientar a redefinição da senha e confirmar se conseguiu entrar.\nHumor: preocupado",
                    ]],
                ]],
                'usage' => [
                    'input_tokens' => 900,
                    'output_tokens' => 70,
                    'total_tokens' => 970,
                ],
            ]),
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-user-002'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
                'reason' => 'Transferido para continuidade do atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();

        $this->assertSame(
            "Resumo: A pessoa não consegue acessar o portal porque a senha é recusada; precisa redefinir o acesso antes de concluir a matrícula.\nPróximo passo: orientar a redefinição da senha e confirmar se conseguiu entrar.",
            $conversation->ai_summary
        );
        $this->assertSame('preocupado', $conversation->ai_sentiment);

        Http::assertSent(function ($request) {
            if ($request->url() !== 'https://api.openai.com/v1/responses') {
                return false;
            }

            $payload = $request->data();
            $input = json_encode($payload['input'] ?? [], JSON_UNESCAPED_UNICODE);

            return str_contains((string) $input, 'Meu login do portal nao entra.')
                && str_contains((string) $input, 'O portal informa senha incorreta e preciso redefinir o acesso antes da matrícula.')
                && str_contains((string) $input, 'Estou validando seu acesso e vou encaminhar para continuidade.')
                && ! str_contains((string) $input, 'Telefone:')
                && ! str_contains((string) $input, 'Setor atual:')
                && ! str_contains((string) $input, 'Atendimento antigo sobre historico escolar.');
        });

        $this->assertDatabaseHas('api_usage_logs', [
            'conversation_id' => $conversation->id,
            'provider' => 'openai',
            'feature' => 'ai_summary',
            'model' => 'gpt-5-nano',
            'input_tokens' => 900,
            'output_tokens' => 70,
            'total_tokens' => 970,
        ]);

        $usageLog = ApiUsageLog::query()->where('conversation_id', $conversation->id)->first();
        $this->assertNotNull($usageLog);
        $this->assertSame('user_transfer', $usageLog->metadata['trigger'] ?? null);

        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'status' => 'sent_simulated',
            'body' => "Resumo da transferencia para o atendente {$targetUser->name}:\nResumo: A pessoa não consegue acessar o portal porque a senha é recusada; precisa redefinir o acesso antes de concluir a matrícula.\nPróximo passo: orientar a redefinição da senha e confirmar se conseguiu entrar.\n\nMensagem interna do sistema. Nao enviada ao cliente.",
        ]);
    }

    public function test_transfer_logs_api_consumption_even_when_summary_returns_empty_output(): void
    {
        [$conversation, $secretaria, , $admin, $assignedUser, $targetUser] = $this->createTransferScenario();
        $conversation->whatsappInstance->update([
            'settings' => array_merge($conversation->whatsappInstance->settings ?? [], [
                'ai_summary_enabled' => true,
                'ai_summary_trigger' => 'on_transfer',
                'ai_summary_model' => 'gpt-5-nano',
            ]),
            'ai_base_url' => 'https://instance-openai.example/v1',
            'ai_api_key' => 'instance-secret-key',
        ]);

        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'text',
            'body' => 'Meu acesso ao portal falhou novamente.',
            'status' => 'read',
            'received_at' => now()->subMinutes(3),
        ]);
        ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $secretaria->id,
            'whatsapp_instance_id' => null,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'message_type' => 'text',
            'body' => 'Ola! Recebemos sua mensagem.',
            'status' => 'sent_simulated',
            'payload' => ['source' => 'auto_reply'],
            'sent_at' => now()->subMinutes(2),
        ]);

        Http::fake([
            'https://instance-openai.example/v1/responses' => Http::response([
                'id' => 'resp_empty_summary_001',
                'model' => 'gpt-5-nano',
                'output' => [
                    ['type' => 'reasoning', 'summary' => []],
                ],
                'usage' => [
                    'input_tokens' => 700,
                    'output_tokens' => 80,
                    'total_tokens' => 780,
                ],
            ]),
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-user-003'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-user", [
                'assigned_user_id' => $targetUser->id,
                'reason' => 'Transferido para continuidade do atendimento.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        $conversation->refresh();
        $this->assertNull($conversation->ai_summary);
        $this->assertDatabaseHas('api_usage_logs', [
            'conversation_id' => $conversation->id,
            'feature' => 'ai_summary',
            'model' => 'gpt-5-nano',
            'input_tokens' => 700,
            'output_tokens' => 80,
            'total_tokens' => 780,
        ]);

        $usageLog = ApiUsageLog::query()->where('conversation_id', $conversation->id)->latest('id')->first();
        $this->assertSame('empty_output', $usageLog->metadata['result'] ?? null);
        $this->assertDatabaseMissing('conversation_messages', [
            'conversation_id' => $conversation->id,
            'payload->source' => 'ai_transfer_summary',
        ]);
    }

    public function test_department_transfer_can_notify_customer_when_enabled_in_instance_settings(): void
    {
        [$conversation, $secretaria, $coordenacao, $admin] = $this->createTransferScenario();

        $conversation->whatsappInstance->update([
            'settings' => array_merge($conversation->whatsappInstance->settings ?? [], [
                'customer_department_transfer_notification_enabled' => true,
                'customer_department_transfer_notification_message' => 'Seu atendimento foi encaminhado para {department}.',
            ]),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'notify-customer-001'],
            ]),
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
                'reason' => 'Encaminhado para o setor correto.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        Http::assertSentCount(1);

        $recorded = Http::recorded();
        $request = $recorded->first()[0];

        $this->assertSame($conversation->contact->phone, $request['number']);
        $this->assertStringContainsString('Seu atendimento foi encaminhado para Coordenacao.', $request['text']);
        $this->assertStringContainsString('Motivo: Encaminhado para o setor correto.', $request['text']);

        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.customer_transfer_notified',
        ]);
    }

    public function test_internal_portal_department_transfer_sends_email_to_destination_department(): void
    {
        Mail::fake();

        [$conversation, $secretaria, $coordenacao, $admin] = $this->createTransferScenario();

        $coordenacao->update([
            'notification_email' => 'coordenacao@example.test',
        ]);

        $conversation->update([
            'origin' => 'internal_portal',
            'subject' => 'Solicitacao interna',
            'requester_user_id' => $admin->id,
            'metadata' => [
                'internal_request_type' => 'request',
                'requester_name' => $admin->name,
            ],
            'last_message' => 'Preciso de apoio da coordenacao.',
        ]);

        $this->actingAs($admin)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
                'reason' => 'Encaminhado para o setor correto.',
            ])
            ->assertRedirect("/conversations/{$conversation->id}");

        Mail::assertSent(RenderedTemplateMail::class, function (RenderedTemplateMail $mail) {
            return $mail->hasTo('coordenacao@example.test')
                && str_contains((string) $mail->templateSubject, 'encaminhada para');
        });
    }

    public function test_viewer_can_view_but_cannot_operate_conversation(): void
    {
        [$conversation, $secretaria, $coordenacao] = $this->createTransferScenario();

        $viewer = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_VIEWER,
        ]);

        $secretaria->users()->attach($viewer->id, [
            'organization_id' => $conversation->organization_id,
            'role' => 'viewer',
            'is_active' => true,
        ]);

        $this->actingAs($viewer)
            ->get("/conversations/{$conversation->id}")
            ->assertOk();

        $this->actingAs($viewer)
            ->post("/conversations/{$conversation->id}/messages", [
                'body' => 'Tentativa de resposta.',
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post("/conversations/{$conversation->id}/transfer-department", [
                'department_id' => $coordenacao->id,
            ])
            ->assertForbidden();

        $this->actingAs($viewer)
            ->post("/conversations/{$conversation->id}/assign")
            ->assertForbidden();

        $this->assertSame('waiting', $conversation->refresh()->status);
        $this->assertNull($conversation->assigned_user_id);
        $this->assertSame($secretaria->id, $conversation->current_department_id);
    }

    public function test_company_can_share_current_transferred_history_without_unlocking_previous_conversations(): void
    {
        [$conversation, $source, $destination, $admin, $sourceUser, , $destinationUser] = $this->createTransferScenario();
        Http::fake();
        $organization = $conversation->organization;
        $previous = Conversation::query()->create([
            'organization_id' => $conversation->organization_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'contact_id' => $conversation->contact_id,
            'current_department_id' => $source->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);
        $seed = function (Conversation $target, Department $department, string $body): ConversationMessage {
            return ConversationMessage::query()->create([
                'organization_id' => $target->organization_id,
                'conversation_id' => $target->id,
                'department_id' => $department->id,
                'whatsapp_instance_id' => $target->whatsapp_instance_id,
                'direction' => 'inbound',
                'sender_type' => 'contact',
                'message_type' => 'text',
                'body' => $body,
                'status' => 'received',
                'received_at' => now(),
            ]);
        };
        $previousMessage = $seed($previous, $source, 'Historico restrito de outro atendimento');
        $original = $seed($conversation, $source, 'Mensagem original do atendimento transferido');

        $this->actingAs($admin)->post("/conversations/{$conversation->id}/transfer-department", [
            'department_id' => $destination->id,
        ])->assertRedirect("/conversations/{$conversation->id}");
        $conversation->refresh();
        $this->assertSame($destination->id, $conversation->current_department_id);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.transferred_department',
            'description' => 'Atendimento encaminhado para outro departamento.',
        ]);
        $current = $seed($conversation, $destination, 'Mensagem do destino');
        $this->actingAs($destinationUser)->get("/conversations/{$conversation->id}")
            ->assertOk()->assertSee($current->body)->assertDontSee($original->body)->assertDontSee($previousMessage->body);

        $organization->update(['settings' => array_merge($organization->settings ?? [], ['share_current_conversation_history' => true])]);

        $this->actingAs($destinationUser)->get("/conversations/{$conversation->id}")
            ->assertOk()->assertSee($original->body)->assertSee($current->body)->assertDontSee($previousMessage->body);
        $this->getJson("/conversations/{$conversation->id}/messages/history?before_id=".($current->id + 1))
            ->assertOk()->assertJsonFragment(['id' => $original->id])->assertJsonMissing(['id' => $previousMessage->id]);
        $this->getJson("/conversations/{$conversation->id}/messages/latest?after_id=0")
            ->assertOk()->assertJsonFragment(['id' => $original->id])->assertJsonMissing(['id' => $previousMessage->id]);
        $this->actingAs($sourceUser)->get("/conversations/{$conversation->id}")->assertForbidden();
        $this->actingAs($destinationUser)->get("/conversations/{$previous->id}")->assertForbidden();

        $hierarchy = app(DepartmentHierarchyService::class);
        $otherOrganization = Organization::query()->create(['name' => 'Outra empresa', 'timezone' => 'America/Sao_Paulo', 'is_active' => true]);
        $outsider = User::factory()->create(['organization_id' => $otherOrganization->id, 'role' => User::ROLE_ADMIN]);
        $this->assertFalse($hierarchy->canViewFullCurrentHistory($conversation->fresh(), $outsider));
        $this->assertTrue($hierarchy->visibleMessagesByIds($conversation->fresh(), $outsider, [$original->id])->isEmpty());

        $organization->update(['settings' => array_merge($organization->settings ?? [], ['share_current_conversation_history' => false])]);
        $this->actingAs($destinationUser)->get("/conversations/{$conversation->id}")
            ->assertOk()->assertDontSee($original->body)->assertSee($current->body);
        $this->getJson("/conversations/{$conversation->id}/messages/history?before_id=".($current->id + 1))
            ->assertOk()->assertJsonMissing(['id' => $original->id]);
    }

    public function test_shared_current_history_attachment_access_is_scoped_and_reversible(): void
    {
        [$conversation, $source, $destination, , $sourceUser, , $destinationUser] = $this->createTransferScenario();
        $organization = $conversation->organization;
        $message = ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $source->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'message_type' => 'document',
            'body' => 'Documento sintetico',
            'status' => 'received',
        ]);
        $attachment = ConversationAttachment::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'conversation_message_id' => $message->id,
            'department_id' => $source->id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'file_size' => 12,
            'storage_disk' => 'local',
            'storage_path' => 'whatsapp-attachments/teste/documento-sintetico.pdf',
            'stored_name' => 'documento-sintetico.pdf',
            'display_name' => 'Documento sintetico.pdf',
            'original_name' => 'Documento sintetico.pdf',
            'metadata' => [],
        ]);
        $conversation->update(['current_department_id' => $destination->id]);
        $service = app(ConversationAttachmentService::class);
        $hierarchy = app(DepartmentHierarchyService::class);
        $this->assertFalse($service->canUserViewAttachment($destinationUser, $attachment->fresh(), $hierarchy));

        $organization->update(['settings' => array_merge($organization->settings ?? [], ['share_current_conversation_history' => true])]);
        $this->assertTrue($service->canUserViewAttachment($destinationUser, $attachment->fresh(), $hierarchy));
        $this->assertTrue($service->canUserViewAttachment($sourceUser, $attachment->fresh(), $hierarchy));
        $this->actingAs($destinationUser)->getJson("/conversations/{$conversation->id}/attachments")
            ->assertOk()->assertSee('Documento sintetico.pdf');

        $organization->update(['settings' => array_merge($organization->settings ?? [], ['share_current_conversation_history' => false])]);
        $this->assertFalse($service->canUserViewAttachment($destinationUser, $attachment->fresh(), $hierarchy));
        $this->getJson("/conversations/{$conversation->id}/attachments")->assertOk()->assertDontSee('Documento sintetico.pdf');
    }

    private function createTransferScenario(): array
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        $secretaria = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $coordenacao = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'is_default' => false,
            'is_active' => true,
            'sort_order' => 2,
        ]);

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

        $admin = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
        ]);
        $assignedUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'phone' => '5511999990001',
        ]);
        $targetUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'phone' => '5511999990002',
        ]);
        $outsideUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ATTENDANT,
            'phone' => '5511999990003',
        ]);
        $responsibleUser = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_RESPONSIBLE,
            'name' => 'Responsavel Coordenacao',
            'phone' => '5511999990004',
        ]);

        $secretaria->users()->attach($assignedUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $secretaria->users()->attach($targetUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $coordenacao->users()->attach($outsideUser->id, [
            'organization_id' => $organization->id,
            'role' => 'attendant',
            'is_active' => true,
        ]);
        $coordenacao->users()->attach($responsibleUser->id, [
            'organization_id' => $organization->id,
            'role' => 'responsible',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $secretaria->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        return [$conversation, $secretaria, $coordenacao, $admin, $assignedUser, $targetUser, $outsideUser, $responsibleUser];
    }
}
