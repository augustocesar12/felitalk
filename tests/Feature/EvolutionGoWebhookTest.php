<?php

namespace Tests\Feature;

use App\Jobs\CaptureInboundConversationAttachment;
use App\Jobs\ProcessDomainEvent;
use App\Jobs\RetryWhatsappOutboundMessage;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationEvent;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\DepartmentPaymentProduct;
use App\Models\DomainEvent;
use App\Models\Organization;
use App\Models\OrganizationStorageUsage;
use App\Models\StaffMember;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Notifications\PortalAlertNotification;
use App\Services\Messaging\OutboundDispatchService;
use App\Services\Messaging\OutboundIntentService;
use App\Services\Messaging\OutboundMessagePurpose;
use App\Services\Messaging\OutboundMessageSource;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\DepartmentSelectionService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\ExternalWhatsAppMessageService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class EvolutionGoWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.evolution_go.webhook_secret', 'test-webhook-secret');
    }

    public function test_qr_scan_waits_for_real_login_and_stale_disconnect_does_not_override_it(): void
    {
        config()->set('services.evolution_go.base_url', 'https://evolution.example.test');
        $instance = $this->createWhatsappInstance();
        $instance->update(['status' => 'awaiting_pairing', 'remote_instance_id' => 'remote-1']);
        Http::fake(['https://evolution.example.test/instance/status' => Http::sequence()
            ->push(['data' => ['Connected' => true, 'LoggedIn' => false]])
            ->push(['data' => ['Connected' => true, 'LoggedIn' => true]]),
            'https://evolution.example.test/instance/info/*' => Http::response(['data' => ['jid' => '5517996655079@s.whatsapp.net']]),
        ]);

        $this->postJson('/webhooks/evolution-go', ['event' => 'QRSuccess', 'instanceId' => $instance->instance_key], $this->headers())
            ->assertOk()->assertJsonPath('status', 'awaiting_pairing');
        $this->postJson('/webhooks/evolution-go', ['event' => 'Disconnected', 'instanceId' => $instance->instance_key], $this->headers())
            ->assertOk()->assertJsonPath('status', 'connected');
        $this->assertSame('connected', $instance->fresh()->status);
        $this->assertSame('5517996655079', $instance->fresh()->phone_number);
    }

    public function test_it_receives_an_inbound_message_and_creates_support_records(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-001'],
            ]),
        ]);

        $response = $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-001',
            'phone' => '5511999999999',
            'body' => 'Ola, preciso falar com a secretaria.',
        ]), $this->headers());

        $response->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('contacts', [
            'organization_id' => $instance->organization_id,
            'phone' => '5511999999999',
            'name' => 'Maria Silva',
        ]);

        $this->assertDatabaseHas('conversations', [
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'status' => 'waiting',
            'last_message' => 'Ola, preciso falar com a secretaria.',
            'unread_count' => 1,
        ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'MSG-001',
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'status' => 'received',
            'body' => 'Ola, preciso falar com a secretaria.',
        ]);

        $this->assertDatabaseHas('conversation_events', [
            'organization_id' => $instance->organization_id,
            'event_type' => 'message.received',
        ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'AUTO-001',
            'direction' => 'outbound',
            'sender_type' => 'system',
            'status' => 'sent',
            'body' => "📋 *Escolha um departamento*\n\nOlá! Para iniciar um novo atendimento, escolha uma das opções abaixo.\n\n*1.* Secretaria\n\nResponda com o *número da opção* desejada.",
        ]);

        $this->assertDatabaseHas('conversation_events', [
            'organization_id' => $instance->organization_id,
            'event_type' => 'department_selection.prompted',
        ]);
    }

    public function test_first_attendant_reply_stops_department_menu_before_customer_selects(): void
    {
        $instance = $this->createWhatsappInstance();
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'MENU-INITIAL']])
                ->push(['key' => ['id' => 'ATTENDANT-REPLY']]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-TAKEOVER-1',
            'phone' => '5511999999999',
            'body' => 'Olá',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()->where('organization_id', $instance->organization_id)->sole();
        $this->assertTrue((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));

        $queuedMenu = app(OutboundIntentService::class)->createSystemText(
            $conversation,
            'Menu ainda pendente',
            OutboundMessageSource::Automation,
            OutboundMessagePurpose::Routing,
            ['source' => 'department_selection', 'event_type' => 'department_selection.invalid'],
        );
        $attendant = User::factory()->create([
            'organization_id' => $instance->organization_id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $this->actingAs($attendant)
            ->postJson("/conversations/{$conversation->id}/messages", ['body' => 'Vou atender por aqui.'])
            ->assertOk();

        $conversation->refresh();
        $this->assertSame('open', $conversation->status);
        $this->assertSame($attendant->id, $conversation->assigned_user_id);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertSame('suppressed', $queuedMenu->fresh()->status);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-TAKEOVER-2',
            'phone' => '5511999999999',
            'body' => '2',
        ]), $this->headers())->assertOk();

        $this->assertSame($attendant->id, $conversation->fresh()->assigned_user_id);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.department_selected',
        ]);
        $this->assertSame(2, ConversationMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->where('status', 'sent')
            ->count());
        Http::assertSentCount(2);
    }

    public function test_suspended_attendance_acknowledges_authenticated_webhook_without_domain_effects(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->organization->update(['settings' => ['feature_entitlements' => ['attendance' => false]]]);
        Http::fake();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key, 'messageId' => 'SUSPENDED-1',
            'phone' => '5511999999999', 'body' => 'Ola',
        ]), $this->headers())->assertOk()->assertJsonPath('reason', 'entitlement_denied');

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('domain_events', 0);
        Http::assertNothingSent();
    }

    public function test_it_routes_new_message_by_keyword_and_renders_department_in_auto_reply(): void
    {
        $instance = $this->createWhatsappInstance();
        $financeiro = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'keyword_routing_enabled' => true,
                'keyword_routing_rules' => 'boleto, mensalidade => Financeiro',
                'auto_reply_message' => 'Seu atendimento foi encaminhado para {department}. Em breve retornaremos.',
            ]),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-ROUTE-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-ROUTE-001',
            'body' => 'Preciso da segunda via do boleto.',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()->firstOrFail();

        $this->assertSame($financeiro->id, $conversation->current_department_id);
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'conversation.auto_routed_department')->exists());
        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'AUTO-ROUTE-001',
            'direction' => 'outbound',
            'sender_type' => 'system',
            'body' => 'Seu atendimento foi encaminhado para Financeiro. Em breve retornaremos.',
        ]);
    }

    public function test_it_creates_portal_notification_for_department_users_when_new_conversation_arrives(): void
    {
        $instance = $this->createWhatsappInstance();
        $department = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();
        $user = User::factory()->create([
            'organization_id' => $instance->organization_id,
            'role' => User::ROLE_ATTENDANT,
        ]);

        $department->users()->attach($user->id, [
            'organization_id' => $instance->organization_id,
            'role' => 'attendant',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-PORTAL-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-PORTAL-001',
            'body' => 'Preciso de atendimento novo.',
        ]), $this->headers())->assertOk();

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $user->id,
            'notifiable_type' => User::class,
            'type' => PortalAlertNotification::class,
        ]);

        $notification = $user->notifications()->latest()->first();

        $this->assertSame('Novo atendimento no seu departamento', $notification->data['title'] ?? null);
        $this->assertStringContainsString('Maria Silva iniciou um novo atendimento', $notification->data['message'] ?? '');
    }

    public function test_it_ignores_duplicate_external_message_ids(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-DUP'],
            ]),
        ]);

        $payload = $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-DUP',
        ]);

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())->assertOk();
        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()
            ->assertJson([
                'success' => true,
                'duplicate' => true,
            ]);

        $this->assertSame(1, ConversationMessage::query()->where('external_message_id', 'MSG-DUP')->count());
        $this->assertSame(1, Conversation::query()->count());
        $this->assertSame(1, ConversationMessage::query()->where('sender_type', 'system')->count());
    }

    public function test_it_rejects_webhook_secret_passed_only_in_query_string(): void
    {
        $instance = $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go?secret=test-webhook-secret', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-QUERY-SECRET',
        ]))
            ->assertUnauthorized()
            ->assertJsonPath('success', false);
    }

    public function test_it_downloads_and_registers_inbound_document_attachment_locally(): void
    {
        Storage::fake('local');
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://media.example.test/documento.pdf' => Http::response('pdf-content', 200, [
                'Content-Type' => 'application/pdf',
            ]),
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-DOC-001'],
            ]),
        ]);

        $payload = [
            'instance' => $instance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'MSG-DOC-001',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => false,
                ],
                'pushName' => 'Maria Silva',
                'message' => [
                    'documentMessage' => [
                        'caption' => 'Segue o laudo.',
                        'url' => 'https://media.example.test/documento.pdf',
                        'mimetype' => 'application/pdf',
                        'fileName' => 'Laudo Final.pdf',
                        'fileLength' => strlen('pdf-content'),
                    ],
                ],
            ],
        ];

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()
            ->assertJson(['success' => true]);

        $message = ConversationMessage::query()
            ->where('external_message_id', 'MSG-DOC-001')
            ->firstOrFail();

        $attachment = ConversationAttachment::query()
            ->where('conversation_message_id', $message->id)
            ->firstOrFail();

        $this->assertSame('document', $message->message_type);
        $this->assertSame('Laudo Final.pdf', $attachment->display_name);
        $this->assertSame('Laudo Final.pdf', $attachment->original_name);
        $this->assertSame(strlen('pdf-content'), $attachment->file_size);
        Storage::disk('local')->assertExists($attachment->storage_path);
    }

    public function test_it_normalizes_inbound_document_size_from_low_high_payload_structure(): void
    {
        Storage::fake('local');
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://media.example.test/documento-low-high.pdf' => Http::response('pdf-content', 200, [
                'Content-Type' => 'application/pdf',
            ]),
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-DOC-LOW-HIGH'],
            ]),
        ]);

        $payload = [
            'instance' => $instance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'MSG-DOC-LOW-HIGH',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => false,
                ],
                'pushName' => 'Maria Silva',
                'message' => [
                    'documentMessage' => [
                        'caption' => 'Segue o contrato.',
                        'url' => 'https://media.example.test/documento-low-high.pdf',
                        'mimetype' => 'application/pdf',
                        'fileName' => 'Contrato.pdf',
                        'fileLength' => [
                            'low' => strlen('pdf-content'),
                            'high' => 0,
                            'unsigned' => 1,
                        ],
                    ],
                ],
            ],
        ];

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()
            ->assertJson(['success' => true]);

        $message = ConversationMessage::query()
            ->where('external_message_id', 'MSG-DOC-LOW-HIGH')
            ->firstOrFail();

        $attachment = ConversationAttachment::query()
            ->where('conversation_message_id', $message->id)
            ->firstOrFail();

        $this->assertSame(strlen('pdf-content'), $attachment->file_size);
    }

    public function test_it_parses_shared_contact_messages_into_readable_text_and_payload(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-CONTACT-001'],
            ]),
        ]);

        $payload = [
            'instance' => $instance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'MSG-CONTACT-001',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => false,
                ],
                'pushName' => 'Maria Silva',
                'message' => [
                    'contactMessage' => [
                        'displayName' => 'Joao Silva',
                        'vcard' => "BEGIN:VCARD\nVERSION:3.0\nFN:Joao Silva\nTEL;type=CELL;type=VOICE:5511912345678\nEND:VCARD",
                    ],
                ],
            ],
        ];

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()
            ->assertJson(['success' => true]);

        $message = ConversationMessage::query()
            ->where('external_message_id', 'MSG-CONTACT-001')
            ->firstOrFail();

        $this->assertSame('contact', $message->message_type);
        $this->assertStringContainsString('Contato compartilhado:', (string) $message->body);
        $this->assertStringContainsString('Joao Silva - 5511912345678', (string) $message->body);
        $this->assertSame('Joao Silva', $message->payload['parsed_shared_contacts'][0]['name'] ?? null);
        $this->assertSame('5511912345678', $message->payload['parsed_shared_contacts'][0]['phone'] ?? null);
    }

    public function test_it_can_create_contact_from_shared_contact_message(): void
    {
        $instance = $this->createWhatsappInstance();
        $organization = Organization::query()->findOrFail($instance->organization_id);
        $department = Department::query()->where('organization_id', $organization->id)->firstOrFail();
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Maria Silva',
            'phone' => '5511999999999',
            'contact_type' => 'unknown',
            'is_active' => true,
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $organization->id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'whatsapp_instance_id' => $instance->id,
            'external_message_id' => 'MSG-CONTACT-CREATE-001',
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $contact->phone,
            'message_type' => 'contact',
            'body' => "Contato compartilhado:\n- Joao Silva - 5511912345678",
            'status' => 'received',
            'payload' => [
                'parsed_shared_contacts' => [
                    [
                        'name' => 'Joao Silva',
                        'phone' => '5511912345678',
                        'vcard' => null,
                    ],
                ],
            ],
            'received_at' => now(),
        ]);

        $this->actingAs($user)
            ->post("/conversations/{$conversation->id}/messages/{$message->id}/shared-contact", [
                'shared_contact_index' => 0,
            ])
            ->assertRedirect("/conversations/{$conversation->id}")
            ->assertSessionHas('success');

        $this->assertDatabaseHas('contacts', [
            'organization_id' => $organization->id,
            'name' => 'Joao Silva',
            'phone' => '5511912345678',
        ]);
    }

    public function test_it_reopens_recent_closed_conversation_for_same_contact(): void
    {
        $instance = $this->createWhatsappInstance();
        $financeiro = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'MENU-REOPEN'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511888888888',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $financeiro->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHours(2),
        ]);

        DomainEvent::query()->create([
            'event_id' => (string) Str::uuid(),
            'organization_id' => $instance->organization_id,
            'conversation_id' => $conversation->id,
            'type' => 'message.received',
            'deduplication_key' => 'old-failed-event:'.$conversation->id,
            'status' => 'failed',
            'payload' => [],
        ]);
        $oldPendingEvent = DomainEvent::query()->create([
            'event_id' => (string) Str::uuid(),
            'organization_id' => $instance->organization_id,
            'conversation_id' => $conversation->id,
            'type' => 'message.received',
            'deduplication_key' => 'old-pending-event:'.$conversation->id,
            'status' => 'pending',
            'payload' => [],
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN',
            'phone' => '5511888888888',
        ]), $this->headers())->assertOk();

        $conversation->refresh();
        $firstInbound = ConversationMessage::query()
            ->where('external_message_id', 'MSG-REOPEN')
            ->firstOrFail();

        $this->assertSame('waiting', $conversation->status);
        $this->assertNull($conversation->closed_at);
        $this->assertNull($conversation->assigned_user_id);
        $this->assertSame($department->id, $conversation->current_department_id);
        $this->assertSame($department->id, $firstInbound->department_id);
        $this->assertSame(1, Conversation::query()->count());
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'conversation.reopened')->exists());
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'message.received')->exists());
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'department_selection.prompted')->exists());
        $this->assertSame(true, $conversation->metadata['awaiting_department_selection'] ?? false);
        $this->assertSame($financeiro->id, $conversation->metadata['previous_closed_department_id'] ?? null);
        $this->assertGreaterThan(0, $conversation->metadata['reopen_domain_event_floor_id'] ?? 0);
        (new ProcessDomainEvent($oldPendingEvent->id, $instance->organization_id))->handle();
        $this->assertSame('superseded_by_reopen', $oldPendingEvent->fresh()->error);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'MENU-REOPEN',
            'direction' => 'outbound',
            'sender_type' => 'system',
        ]);
    }

    public function test_internal_shortcut_has_priority_over_reopened_department_selection_menu(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Ana Paula',
            'staff_type' => 'employee',
            'phone' => '5511911112222',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'MENU-INTERNAL-OVERRIDE'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511911112222',
            'contact_type' => 'unknown',
        ]);

        Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'metadata' => DepartmentSelectionService::awaitingMetadata(),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-OVERRIDE',
            'phone' => '5511911112222',
            'body' => '/etec',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()
            ->where('contact_id', $contact->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertTrue((bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertSame(2, Conversation::query()->where('contact_id', $contact->id)->count());
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'department_selection.invalid',
        ]);
    }

    public function test_internal_shortcut_has_priority_even_after_reopened_menu_was_already_prompted(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Ana Paula',
            'staff_type' => 'employee',
            'phone' => '5511911112222',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'MENU-INTERNAL-OVERRIDE-PROMPTED'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511911112222',
            'contact_type' => 'unknown',
        ]);

        Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'metadata' => array_merge(
                DepartmentSelectionService::awaitingMetadata(),
                ['department_selection_prompted_at' => now()->toISOString()]
            ),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-OVERRIDE-PROMPTED',
            'phone' => '5511911112222',
            'body' => '/interno',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()
            ->where('contact_id', $contact->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertTrue((bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertSame(2, Conversation::query()->where('contact_id', $contact->id)->count());
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'department_selection.invalid',
        ]);
    }

    public function test_it_stores_contact_profile_photo_from_whatsapp_payload(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'MENU-PHOTO-001'],
            ]),
        ]);

        $payload = [
            'instance' => $instance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'MSG-PHOTO-001',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => false,
                ],
                'pushName' => 'Maria Silva',
                'profilePicUrl' => 'https://cdn.example.test/maria-silva.jpg',
                'message' => [
                    'conversation' => 'Oi, tudo bem?',
                ],
            ],
        ];

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()
            ->assertJson(['success' => true]);

        $contact = Contact::query()
            ->where('organization_id', $instance->organization_id)
            ->where('phone', '5511999999999')
            ->firstOrFail();

        $this->assertSame('https://cdn.example.test/maria-silva.jpg', $contact->photoUrl());
    }

    public function test_it_routes_reopened_conversation_after_customer_selects_department(): void
    {
        $instance = $this->createWhatsappInstance();
        $financeiro = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Financeiro',
            'slug' => 'financeiro',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'MENU-001']])
                ->push(['key' => ['id' => 'CONFIRM-001']]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511777777777',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHours(1),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-MENU',
            'phone' => '5511777777777',
            'body' => 'Quero um novo atendimento.',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-CHOICE',
            'phone' => '5511777777777',
            'body' => '2',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame($financeiro->id, $conversation->current_department_id);
        $this->assertSame('waiting', $conversation->status);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'conversation.department_selected')->exists());
        $this->assertTrue(ConversationEvent::query()->where('event_type', 'department_selection.confirmed')->exists());
    }

    public function test_internal_departments_do_not_appear_in_reopen_selection_menu(): void
    {
        $instance = $this->createWhatsappInstance();
        Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Direcao',
            'slug' => 'direcao',
            'is_active' => true,
            'is_public_entry' => false,
            'sort_order' => 99,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'MENU-INTERNO-001'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();
        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511666660000',
            'contact_type' => 'unknown',
        ]);

        Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHour(),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-INTERNO',
            'phone' => '5511666660000',
            'body' => 'Quero falar novamente.',
        ]), $this->headers())->assertOk();

        $menuMessage = ConversationMessage::query()
            ->where('sender_type', 'system')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringContainsString('Secretaria', $menuMessage->body);
        $this->assertStringNotContainsString('Direcao', $menuMessage->body);
    }

    public function test_reopened_flow_does_not_send_generic_auto_reply_again_after_department_selection(): void
    {
        $instance = $this->createWhatsappInstance();
        Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Coordenacao',
            'slug' => 'coordenacao',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'MENU-010']])
                ->push(['key' => ['id' => 'CONFIRM-010']]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511666666666',
            'contact_type' => 'unknown',
        ]);

        Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHours(1),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-MENU-2',
            'phone' => '5511666666666',
            'body' => 'oi',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-CHOICE-2',
            'phone' => '5511666666666',
            'body' => '2',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-AFTER-2',
            'phone' => '5511666666666',
            'body' => 'Preciso de ajuda agora.',
        ]), $this->headers())->assertOk();

        $this->assertSame(2, ConversationMessage::query()->where('sender_type', 'system')->count());
        $this->assertSame(0, ConversationEvent::query()->where('event_type', 'auto_reply.sent')->count());
        Http::assertSentCount(2);
    }

    public function test_reopened_conversation_clears_old_payment_flow_and_prompts_sales_menu_after_department_selection(): void
    {
        $instance = $this->createWhatsappInstance();
        $secretaria = Department::query()
            ->where('organization_id', $instance->organization_id)
            ->where('slug', 'secretaria')
            ->firstOrFail();
        $financeiro = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Departamento de Teste',
            'slug' => 'departamento-de-teste',
            'is_active' => true,
            'is_public_entry' => true,
            'payment_enabled' => true,
            'payment_provider' => 'abacatepay',
            'payment_settings' => [
                'api_key' => 'abc_dev_WmFwDFLcZzguQy202N2h22fH',
                'webhook_secret' => 'etec',
                'base_url' => 'https://api.abacatepay.com/v2',
                'expires_in' => 3600,
                'default_amount' => 15000,
                'default_description' => 'Inscricao evento ETEC',
                'last_test_status' => 'success',
                'validated_at' => now()->subMinute()->toIso8601String(),
            ],
            'sort_order' => 2,
        ]);

        DepartmentPaymentProduct::query()->create([
            'organization_id' => $instance->organization_id,
            'department_id' => $financeiro->id,
            'name' => 'Ingresso',
            'description' => 'Entrada individual',
            'amount' => 3500,
            'requires_student_context' => false,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'MENU-REOPEN-CLEAR-001']])
                ->push(['key' => ['id' => 'MENU-REOPEN-CLEAR-002']])
                ->push(['key' => ['id' => 'MENU-REOPEN-CLEAR-003']]),
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511770001111',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $financeiro->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHour(),
            'metadata' => [
                'payment_flow_active' => true,
                'payment_flow_step' => 'payer_name',
                'payment_flow_data' => ['phone' => $contact->phone],
                'awaiting_sales_menu_choice' => true,
                'sales_menu_prompted_at' => now()->subMinute()->toIso8601String(),
            ],
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-CLEAR-1',
            'phone' => $contact->phone,
            'body' => 'Oi',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame($secretaria->id, $conversation->current_department_id);
        $this->assertTrue((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['awaiting_sales_menu_choice'] ?? false));

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-CLEAR-2',
            'phone' => $contact->phone,
            'body' => '2',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame($financeiro->id, $conversation->current_department_id);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['payment_flow_active'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['awaiting_sales_menu_choice'] ?? false));
        $this->assertDatabaseHas('conversation_messages', [
            'conversation_id' => $conversation->id,
            'sender_type' => 'system',
            'body' => "Ola! Escolha uma opcao:\n\n1. Ver produtos\n2. Falar com atendente\n3. Ver status do pedido\n\nProdutos em destaque:\n- Ingresso - R$ 35,00\n\nResponda com o numero da opcao desejada.",
        ]);
        $this->assertDatabaseMissing('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => 'Informe o nome completo do solicitante.',
        ]);
    }

    public function test_department_selection_has_priority_over_stale_payment_flow_state(): void
    {
        $instance = $this->createWhatsappInstance();
        $secretaria = Department::query()
            ->where('organization_id', $instance->organization_id)
            ->where('slug', 'secretaria')
            ->firstOrFail();
        $financeiro = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Departamento de Teste',
            'slug' => 'departamento-de-teste',
            'is_active' => true,
            'is_public_entry' => true,
            'sort_order' => 2,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'DEPT-FIRST-001'],
            ]),
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511770002222',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $secretaria->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'metadata' => [
                'awaiting_department_selection' => true,
                'department_selection_prompted_at' => now()->subMinute()->toIso8601String(),
                'payment_flow_active' => true,
                'payment_flow_step' => 'related_to_student',
                'payment_flow_data' => ['phone' => $contact->phone],
            ],
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-DEPT-FIRST-1',
            'phone' => $contact->phone,
            'body' => '2',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame($financeiro->id, $conversation->current_department_id);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.department_selected',
        ]);
        $this->assertDatabaseMissing('conversation_messages', [
            'conversation_id' => $conversation->id,
            'body' => 'Resposta invalida. Voce e responsavel por alguma aluna da ETEC? Responda: SIM ou NAO.',
        ]);
    }

    public function test_reopened_flow_does_not_send_generic_auto_reply_when_department_menu_is_disabled(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'reopen_department_menu_enabled' => false,
            ]),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-DISABLED-001'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511444444444',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHour(),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-DISABLED',
            'phone' => '5511444444444',
            'body' => 'Quero falar novamente.',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame('waiting', $conversation->status);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertSame(0, ConversationMessage::query()->where('sender_type', 'system')->count());
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'department_selection.skipped_disabled',
        ]);
        Http::assertSentCount(0);
    }

    public function test_reopened_flow_does_not_send_generic_auto_reply_when_no_public_departments_exist(): void
    {
        $instance = $this->createWhatsappInstance();

        Department::query()
            ->where('organization_id', $instance->organization_id)
            ->update(['is_public_entry' => false]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-NOPUBLIC-001'],
            ]),
        ]);

        $department = Department::query()->where('organization_id', $instance->organization_id)->first();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511333333333',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHour(),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-REOPEN-NOPUBLIC',
            'phone' => '5511333333333',
            'body' => 'Novo contato.',
        ]), $this->headers())->assertOk();

        $conversation->refresh();

        $this->assertSame('waiting', $conversation->status);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertSame(0, ConversationMessage::query()->where('sender_type', 'system')->count());
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'department_selection.skipped_no_public_departments',
        ]);
        Http::assertSentCount(0);
    }

    public function test_auto_reply_respects_cooldown(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update(['settings' => ['reopen_department_menu_enabled' => false]]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-COOLDOWN'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-COOLDOWN-1',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-COOLDOWN-2',
            'body' => 'Outra mensagem.',
        ]), $this->headers())->assertOk();

        $this->assertSame(1, ConversationEvent::query()->where('event_type', 'auto_reply.sent')->count());
        $this->assertSame(1, ConversationMessage::query()->where('sender_type', 'system')->count());
        Http::assertSentCount(1);
    }

    public function test_auto_reply_keeps_legacy_cooldown_when_policy_flag_is_on_but_governor_is_off(): void
    {
        config([
            'message_governor.enabled' => false,
            'message_governor.cooldown.enabled' => true,
        ]);
        $this->createWhatsappInstance()->update(['settings' => ['reopen_department_menu_enabled' => false]]);
        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-LEGACY-MASTER-OFF'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-LEGACY-MASTER-OFF-1',
        ]), $this->headers())->assertOk();
        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-LEGACY-MASTER-OFF-2',
            'body' => 'Nova mensagem dentro da janela.',
        ]), $this->headers())->assertOk();

        $this->assertSame(1, ConversationMessage::query()->where('sender_type', 'system')->count());
        Http::assertSentCount(1);
    }

    public function test_keyword_routing_ignores_internal_only_departments(): void
    {
        $instance = $this->createWhatsappInstance();
        Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Direcao',
            'slug' => 'direcao',
            'is_active' => true,
            'is_public_entry' => false,
            'sort_order' => 2,
        ]);

        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'keyword_routing_enabled' => true,
                'keyword_routing_rules' => 'diretor, diretoria => Direcao',
            ]),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-INTERNAL-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => $instance->instance_key,
            'messageId' => 'MSG-INTERNAL-001',
            'body' => 'Quero falar com o diretor.',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()->firstOrFail();
        $secretaria = Department::query()
            ->where('organization_id', $instance->organization_id)
            ->where('slug', 'secretaria')
            ->firstOrFail();

        $this->assertSame($secretaria->id, $conversation->current_department_id);
        $this->assertFalse(ConversationEvent::query()->where('event_type', 'conversation.auto_routed_department')->exists());
    }

    public function test_linked_device_message_is_recorded_once_and_pauses_automation(): void
    {
        $instance = $this->createWhatsappInstance();
        Http::fake();
        $payload = $this->payload(['messageId' => 'MSG-FROM-ME', 'fromMe' => true, 'body' => 'Vou ajudar.']);

        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()->assertJson(['success' => true, 'external_outbound' => true]);
        $this->postJson('/webhooks/evolution-go', $payload, $this->headers())
            ->assertOk()->assertJson(['duplicate' => true]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'external_message_id' => 'MSG-FROM-ME',
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'status' => 'sent',
            'body' => 'Vou ajudar.',
        ]);
        $conversation = Conversation::where('organization_id', $instance->organization_id)->firstOrFail();
        $this->assertTrue($conversation->requires_human);
        $this->assertFalse($conversation->bot_enabled);
        $this->assertTrue(ExternalWhatsAppMessageService::humanHandoffActive($conversation));
        $this->assertSame(1, ConversationMessage::count());
        $automated = app(OutboundIntentService::class)->createSystemText(
            $conversation, 'Resposta automática', OutboundMessageSource::Automation, OutboundMessagePurpose::Routing,
        );
        app(OutboundDispatchService::class)->dispatch($automated);
        $this->assertSame('suppressed', $automated->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_linked_device_echo_does_not_duplicate_a_felitalk_message(): void
    {
        $instance = $this->createWhatsappInstance();
        $this->postJson('/webhooks/evolution-go', $this->payload(), $this->headers())->assertOk();
        $conversation = Conversation::where('organization_id', $instance->organization_id)->firstOrFail();
        ConversationMessage::create([
            'organization_id' => $instance->organization_id,
            'conversation_id' => $conversation->id,
            'whatsapp_instance_id' => $instance->id,
            'external_message_id' => 'PANEL-ECHO',
            'direction' => 'outbound',
            'sender_type' => 'attendant',
            'message_type' => 'text',
            'body' => 'Resposta do painel',
            'status' => 'sent',
        ]);
        $count = ConversationMessage::where('direction', 'outbound')->count();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'PANEL-ECHO', 'fromMe' => true, 'body' => 'Resposta do painel',
        ]), $this->headers())->assertOk()->assertJson(['duplicate' => true]);
        $this->assertSame($count, ConversationMessage::where('direction', 'outbound')->count());
    }

    public function test_native_linked_device_uses_chat_recipient_instead_of_own_sender(): void
    {
        $parsed = app(EvolutionGoService::class)->parseIncomingMessage([
            'instanceId' => 'school-main',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-OUT', 'IsFromMe' => true,
                    'Sender' => '5511888888888@s.whatsapp.net',
                    'Chat' => '5511999999999@s.whatsapp.net',
                ],
                'Message' => ['conversation' => 'Olá'],
            ],
        ]);
        $this->assertTrue($parsed['from_me']);
        $this->assertSame('5511999999999', $parsed['phone']);
    }

    public function test_group_messages_are_still_ignored(): void
    {
        $this->createWhatsappInstance();
        Http::fake();
        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-GROUP', 'remoteJid' => '120363123456789@g.us',
        ]), $this->headers())->assertOk()->assertJson(['ignored' => true, 'reason' => 'group']);
        $this->assertSame(0, Conversation::count());
        Http::assertNothingSent();
    }

    public function test_whatsapp_channels_and_broadcasts_never_create_conversations(): void
    {
        $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-CHANNEL',
            'remoteJid' => '120363172867223601@newsletter',
        ]), $this->headers())->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'channel',
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-STATUS',
            'remoteJid' => 'status@broadcast',
        ]), $this->headers())->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'broadcast',
        ]);

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_internal_service_can_be_disabled_without_affecting_external_flow(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-DISABLED-INTERNAL'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-DISABLED-001',
            'body' => 'Preciso falar com a secretaria.',
        ]), $this->headers())->assertOk();

        $this->assertDatabaseHas('conversation_messages', [
            'external_message_id' => 'AUTO-DISABLED-INTERNAL',
            'sender_type' => 'system',
            'body' => "📋 *Escolha um departamento*\n\nOlá! Para iniciar um novo atendimento, escolha uma das opções abaixo.\n\n*1.* Secretaria\n\nResponda com o *número da opção* desejada.",
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'event_type' => 'internal_service.audience_prompted',
        ]);
    }

    public function test_internal_service_shortcut_prompts_for_registration_and_routes_after_valid_registration(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'RH',
            'slug' => 'rh',
            'is_active' => true,
            'is_internal_entry' => true,
            'sort_order' => 2,
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Carlos Henrique',
            'staff_type' => 'teacher',
            'registration_code' => 'PROF-001',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'INTERNAL-AUDIENCE-001']])
                ->push(['key' => ['id' => 'INTERNAL-REGISTRATION-001']])
                ->push(['key' => ['id' => 'INTERNAL-MENU-001']])
                ->push(['key' => ['id' => 'INTERNAL-CONFIRM-001']]),
        ]);

        $phone = '5511988887777';

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-STEP-1',
            'phone' => $phone,
            'body' => '/etec',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-STEP-2',
            'phone' => $phone,
            'body' => 'PROF-001',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-STEP-3',
            'phone' => $phone,
            'body' => '1',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-STEP-4',
            'phone' => $phone,
            'body' => '1',
        ]), $this->headers())->assertOk();

        $contact = Contact::query()->where('phone', $phone)->firstOrFail();
        $conversation = Conversation::query()->where('contact_id', $contact->id)->firstOrFail();
        $rh = Department::query()->where('organization_id', $instance->organization_id)->where('slug', 'rh')->firstOrFail();

        $this->assertSame('employee', $contact->contact_type);
        $this->assertSame('staff_member', $contact->metadata['internal_identity_type'] ?? null);
        $this->assertSame($rh->id, $conversation->current_department_id);
        $this->assertFalse((bool) ($conversation->metadata['awaiting_internal_department_selection'] ?? false));
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.registration_prompted',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.department_confirmed',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.audience_prompted',
        ]);
    }

    public function test_internal_service_keeps_external_flow_for_regular_messages_even_when_enabled(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-INTERNAL-ENABLED-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-ENABLED-001',
            'body' => 'Bom dia, preciso falar com a secretaria.',
        ]), $this->headers())->assertOk();

        $this->assertDatabaseHas('conversation_messages', [
            'external_message_id' => 'AUTO-INTERNAL-ENABLED-001',
            'sender_type' => 'system',
            'body' => "📋 *Escolha um departamento*\n\nOlá! Para iniciar um novo atendimento, escolha uma das opções abaixo.\n\n*1.* Secretaria\n\nResponda com o *número da opção* desejada.",
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'event_type' => 'internal_service.audience_prompted',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'event_type' => 'internal_service.registration_prompted',
        ]);
    }

    public function test_internal_service_recognizes_staff_member_by_phone_and_opens_internal_menu(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_internal_entry' => true,
            'sort_order' => 2,
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Ana Paula',
            'staff_type' => 'employee',
            'phone' => '5511977776666',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'INTERNAL-BY-PHONE-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-INTERNAL-BY-PHONE',
            'phone' => '5511977776666',
            'body' => '/professor',
        ]), $this->headers())->assertOk();

        $contact = Contact::query()->where('phone', '5511977776666')->firstOrFail();
        $conversation = Conversation::query()->where('contact_id', $contact->id)->firstOrFail();

        $this->assertTrue((bool) ($contact->metadata['internal_trusted_by_phone'] ?? false));
        $this->assertTrue((bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.registration_prompted',
        ]);
    }

    public function test_trusted_internal_contact_regular_message_stays_in_external_flow(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Ana Paula',
            'staff_type' => 'employee',
            'phone' => '5511977776666',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-TRUSTED-EXTERNAL-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TRUSTED-EXTERNAL-001',
            'phone' => '5511977776666',
            'body' => 'Preciso falar com a secretaria.',
        ]), $this->headers())->assertOk();

        $contact = Contact::query()->where('phone', '5511977776666')->firstOrFail();
        $conversation = Conversation::query()->where('contact_id', $contact->id)->firstOrFail();

        $this->assertFalse((bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
    }

    public function test_internal_shortcut_creates_new_conversation_and_regular_messages_return_to_external_conversation(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        $ti = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
            'sort_order' => 2,
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Carlos Henrique',
            'staff_type' => 'teacher',
            'registration_code' => 'PROF-001',
            'is_active' => true,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511966665555',
            'contact_type' => 'unknown',
        ]);

        $externalDepartment = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();

        $externalConversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $externalDepartment->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'last_message' => 'Conversa externa anterior',
            'last_message_at' => now()->subMinutes(10),
            'unread_count' => 0,
            'metadata' => [
                'service_audience' => 'external',
            ],
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'NEW-INTERNAL-001']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-002']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-003']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-004']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-005']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-006']])
                ->push(['key' => ['id' => 'NEW-INTERNAL-007']])
                ->push(['key' => ['id' => 'EXTERNAL-AUTO-001']]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-1',
            'phone' => $contact->phone,
            'body' => '/interno',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-2',
            'phone' => $contact->phone,
            'body' => 'PROF-001',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-3',
            'phone' => $contact->phone,
            'body' => '2',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-4',
            'phone' => $contact->phone,
            'body' => '1',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-5',
            'phone' => $contact->phone,
            'body' => 'Computador sem teclado',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-6',
            'phone' => $contact->phone,
            'body' => 'Laboratorio 2 maquina 20',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-INT-7',
            'phone' => $contact->phone,
            'body' => 'O teclado esta quebrado',
        ]), $this->headers())->assertOk();

        $ticketConversation = Conversation::query()
            ->where('contact_id', $contact->id)
            ->where('metadata->internal_request_type', 'ticket')
            ->latest('id')
            ->firstOrFail();

        $this->assertNotSame($externalConversation->id, $ticketConversation->id);
        $this->assertSame($ti->id, $ticketConversation->current_department_id);
        $this->assertSame(2, Conversation::query()->where('contact_id', $contact->id)->count());

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-EXTERNAL-BACK-1',
            'phone' => $contact->phone,
            'body' => 'Agora preciso falar com a secretaria',
        ]), $this->headers())->assertOk();

        $externalInbound = ConversationMessage::query()
            ->where('external_message_id', 'MSG-EXTERNAL-BACK-1')
            ->firstOrFail();

        $this->assertSame($externalConversation->id, $externalInbound->conversation_id);
    }

    public function test_closed_internal_conversation_reopens_as_external_menu_without_reusing_internal_flags(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        $defaultDepartment = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();
        $ti = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
            'sort_order' => 2,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511944443333',
            'contact_type' => 'employee',
        ]);

        Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $ti->id,
            'status' => 'closed',
            'priority' => 'normal',
            'origin' => 'whatsapp',
            'closed_at' => now()->subHour(),
            'metadata' => [
                'service_audience' => 'internal',
                'awaiting_internal_menu_choice' => true,
                'internal_request_type' => 'ticket',
                'internal_ticket_location' => 'Laboratorio 2 maquina 20',
            ],
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'REOPEN-EXTERNAL-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-REOPEN-EXTERNAL-001',
            'phone' => $contact->phone,
            'body' => 'Bom dia',
        ]), $this->headers())->assertOk();

        $conversation = Conversation::query()->where('contact_id', $contact->id)->firstOrFail();

        $this->assertSame('waiting', $conversation->status);
        $this->assertSame($defaultDepartment->id, $conversation->current_department_id);
        $this->assertTrue((bool) ($conversation->metadata['awaiting_department_selection'] ?? false));
        $this->assertFalse((bool) ($conversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertSame('external', $conversation->metadata['service_audience'] ?? null);
        $this->assertNull($conversation->metadata['internal_request_type'] ?? null);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'department_selection.prompted',
        ]);
        $this->assertDatabaseMissing('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.menu_prompted',
        ]);
    }

    public function test_regular_message_does_not_reuse_open_ticket_conversation_or_change_ticket_department(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        $defaultDepartment = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();
        $ti = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Tecnologia da Informacao e Comunicacao',
            'slug' => 'tic',
            'is_active' => true,
            'is_ticket_department' => true,
            'sort_order' => 2,
        ]);

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511933332222',
            'contact_type' => 'employee',
        ]);

        $ticketConversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $ti->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'subject' => 'Teclado quebrado',
            'origin' => 'whatsapp',
            'last_message' => 'O teclado esta quebrado.',
            'last_message_at' => now()->subMinutes(5),
            'unread_count' => 0,
            'metadata' => [
                'service_audience' => 'internal',
                'internal_request_type' => 'ticket',
                'internal_ticket_location' => 'Laboratorio 2 maquina 20',
                'internal_ticket_details' => 'O teclado esta quebrado.',
            ],
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'EXTERNAL-MENU-NEW-001'],
            ]),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-NEW-EXTERNAL-001',
            'phone' => $contact->phone,
            'body' => 'Bom dia',
        ]), $this->headers())->assertOk();

        $externalConversation = Conversation::query()
            ->where('contact_id', $contact->id)
            ->where('id', '!=', $ticketConversation->id)
            ->latest('id')
            ->firstOrFail();

        $ticketConversation->refresh();

        $this->assertSame(2, Conversation::query()->where('contact_id', $contact->id)->count());
        $this->assertSame($ti->id, $ticketConversation->current_department_id);
        $this->assertSame('ticket', $ticketConversation->metadata['internal_request_type'] ?? null);
        $this->assertSame($defaultDepartment->id, $externalConversation->current_department_id);
        $this->assertFalse((bool) ($externalConversation->metadata['awaiting_internal_menu_choice'] ?? false));
        $this->assertNull($externalConversation->metadata['internal_request_type'] ?? null);
    }

    public function test_internal_service_shortcut_can_open_ticket_and_collect_required_information(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update([
            'settings' => array_merge($instance->settings ?? [], [
                'internal_service_enabled' => true,
            ]),
        ]);

        $ti = Department::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'TI',
            'slug' => 'ti',
            'is_active' => true,
            'is_ticket_department' => true,
            'sort_order' => 2,
        ]);

        StaffMember::query()->create([
            'organization_id' => $instance->organization_id,
            'name' => 'Carlos Henrique',
            'staff_type' => 'teacher',
            'registration_code' => 'PROF-001',
            'is_active' => true,
        ]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::sequence()
                ->push(['key' => ['id' => 'INTERNAL-TICKET-001']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-002']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-003']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-004']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-005']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-006']])
                ->push(['key' => ['id' => 'INTERNAL-TICKET-007']]),
        ]);

        $phone = '5511966665555';

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-1',
            'phone' => $phone,
            'body' => '/interno',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-2',
            'phone' => $phone,
            'body' => 'PROF-001',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-3',
            'phone' => $phone,
            'body' => '2',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-4',
            'phone' => $phone,
            'body' => '1',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-5',
            'phone' => $phone,
            'body' => 'Computador nao liga',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-6',
            'phone' => $phone,
            'body' => 'Sala 12 - laboratorio 2',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-TICKET-STEP-7',
            'phone' => $phone,
            'body' => 'Ao apertar o botao ele nao apresenta imagem nem acende leds.',
        ]), $this->headers())->assertOk();

        $contact = Contact::query()->where('phone', $phone)->firstOrFail();
        $conversation = Conversation::query()->where('contact_id', $contact->id)->firstOrFail();

        $this->assertSame($ti->id, $conversation->current_department_id);
        $this->assertSame('ticket', $conversation->metadata['internal_request_type'] ?? null);
        $this->assertSame('Computador nao liga', $conversation->subject);
        $this->assertSame('Sala 12 - laboratorio 2', $conversation->metadata['internal_ticket_location'] ?? null);
        $this->assertSame('Ao apertar o botao ele nao apresenta imagem nem acende leds.', $conversation->metadata['internal_ticket_details'] ?? null);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'conversation.internal_ticket_created',
        ]);
        $this->assertDatabaseHas('conversation_events', [
            'conversation_id' => $conversation->id,
            'event_type' => 'internal_service.ticket_created',
        ]);
    }

    public function test_auto_reply_uncertain_delivery_does_not_break_webhook(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->update(['settings' => ['reopen_department_menu_enabled' => false]]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'message' => 'Instance disconnected',
            ], 503),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-AUTO-FAIL',
        ]), $this->headers())->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'MSG-AUTO-FAIL',
            'direction' => 'inbound',
            'status' => 'received',
        ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'status' => 'sending',
        ]);

        $message = ConversationMessage::query()
            ->where('organization_id', $instance->organization_id)
            ->where('direction', 'outbound')
            ->sole();
        $this->assertTrue($message->payload['delivery_uncertain']);
        $this->assertTrue($message->payload['requires_reconciliation']);

        $this->assertDatabaseHas('conversation_events', [
            'organization_id' => $instance->organization_id,
            'event_type' => 'auto_reply.delivery_uncertain',
        ]);
    }

    public function test_auto_reply_uncertain_delivery_still_respects_cooldown(): void
    {
        Queue::fake([RetryWhatsappOutboundMessage::class]);

        $this->createWhatsappInstance()->update(['settings' => ['reopen_department_menu_enabled' => false]]);

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'message' => 'Instance disconnected',
            ], 503),
        ]);

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-AUTO-FAIL-1',
        ]), $this->headers())->assertOk();

        $this->postJson('/webhooks/evolution-go', $this->payload([
            'messageId' => 'MSG-AUTO-FAIL-2',
            'body' => 'Ainda aguardando retorno.',
        ]), $this->headers())->assertOk();

        $this->assertSame(1, ConversationMessage::query()->where('sender_type', 'system')->count());
        $this->assertSame(1, ConversationEvent::query()->where('event_type', 'auto_reply.delivery_uncertain')->count());
        Http::assertSentCount(1);
    }

    public function test_it_accepts_messages_update_webhooks_without_creating_new_records(): void
    {
        $this->createWhatsappInstance();

        Http::fake();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'messages.update',
            'instance' => 'school-main',
            'data' => [
                'key' => [
                    'id' => 'MSG-UPDATE-001',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => false,
                ],
            ],
        ], $this->headers())->assertOk()
            ->assertJson([
                'success' => true,
                'updated' => false,
            ]);

        $this->assertSame(0, Conversation::query()->count());
        $this->assertSame(0, ConversationMessage::query()->count());
        Http::assertNothingSent();
    }

    public function test_it_ignores_non_message_events_without_a_phone_and_does_not_request_a_retry(): void
    {
        $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Receipt',
            'instance' => 'school-main',
            'data' => [
                'receipt' => ['type' => 'read'],
            ],
        ], $this->headers())->assertOk()
            ->assertJson([
                'success' => true,
                'ignored' => true,
                'reason' => 'unsupported_event',
            ]);

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_it_ignores_a_malformed_message_without_a_phone_instead_of_returning_500(): void
    {
        $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instance' => 'school-main',
            'data' => [
                'Info' => [
                    'ID' => 'MSG-WITHOUT-PHONE',
                    'PushName' => 'Contato sem numero',
                ],
                'Message' => [
                    'conversation' => 'Teste sem remetente.',
                ],
            ],
        ], $this->headers())->assertOk()
            ->assertJson([
                'success' => true,
                'ignored' => true,
                'reason' => 'missing_phone',
            ]);

        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_it_processes_the_native_evolution_go_message_payload(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => [
                'driver' => 'evolution_go_native',
                'auto_reply_enabled' => false,
            ],
        ])->save();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'instanceName' => 'school-main',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-MSG-001',
                    'Sender' => '5511987654321:7@s.whatsapp.net',
                    'PushName' => 'Cliente Native',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                    'Timestamp' => now()->toIso8601String(),
                ],
                'Message' => [
                    'conversation' => 'Mensagem no formato nativo.',
                ],
            ],
        ], $this->headers())->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('contacts', [
            'organization_id' => $instance->organization_id,
            'phone' => '5511987654321',
            'name' => 'Cliente Native',
        ]);
        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'NATIVE-MSG-001',
            'direction' => 'inbound',
            'body' => 'Mensagem no formato nativo.',
            'status' => 'received',
        ]);
    }

    public function test_native_parser_uses_safe_media_references_and_sanitizes_the_persisted_payload_copy(): void
    {
        $service = app(EvolutionGoService::class);
        $binary = base64_encode(str_repeat('native-image-binary', 100));
        $cases = [
            'image uppercase URL with base64' => [
                'image',
                ['base64' => $binary, 'imageMessage' => ['URL' => 'https://media.example.test/image.jpg', 'mimetype' => 'image/jpeg']],
                'https://media.example.test/image.jpg',
            ],
            'image lowercase url without base64' => [
                'image',
                ['imageMessage' => ['url' => 'https://media.example.test/image-no-base64.jpg', 'mimetype' => 'image/jpeg']],
                'https://media.example.test/image-no-base64.jpg',
            ],
            'audio media_url' => [
                'audio',
                ['audioMessage' => ['media_url' => 'https://media.example.test/audio.ogg', 'mimetype' => 'audio/ogg']],
                'https://media.example.test/audio.ogg',
            ],
            'video mediaUrl' => [
                'video',
                ['mediaUrl' => 'https://media.example.test/video.mp4', 'videoMessage' => ['mimetype' => 'video/mp4']],
                'https://media.example.test/video.mp4',
            ],
            'document directPath fallback' => [
                'document',
                ['documentMessage' => ['directPath' => '/v/t62.7119/document.enc', 'mimetype' => 'application/pdf', 'fileName' => 'documento.pdf']],
                '/v/t62.7119/document.enc',
            ],
        ];

        foreach ($cases as $label => [$type, $message, $expectedReference]) {
            $payload = [
                'event' => 'Message',
                'instanceId' => 'native-instance-123',
                'apikey' => 'must-not-be-persisted',
                'data' => [
                    'Info' => [
                        'ID' => 'NATIVE-'.strtoupper($type),
                        'Sender' => '5511987654321@s.whatsapp.net',
                        'MediaType' => $type,
                        'IsFromMe' => false,
                        'IsGroup' => false,
                    ],
                    'Message' => $message,
                ],
            ];
            $original = $payload;

            $parsed = $service->parseIncomingMessage($payload);

            $this->assertSame($expectedReference, $parsed['media_url'], $label);
            $this->assertSame($type, $parsed['message_type'], $label);
            $this->assertFalse(str_starts_with((string) $parsed['media_url'], 'data:'), $label);
            $this->assertArrayNotHasKey('apikey', $parsed['payload'], $label);
            $this->assertArrayNotHasKey('base64', $parsed['payload']['data']['Message'], $label);
            $this->assertSame($original, $payload, $label.' must not mutate the request payload');
            $this->assertSame(
                $message[$type.'Message'] ?? null,
                $parsed['payload']['data']['Message'][$type.'Message'] ?? null,
                $label.' must preserve provider media metadata',
            );
        }
    }

    public function test_native_base64_webhook_persists_only_metadata_and_later_capture_is_quota_accounted_and_idempotent(): void
    {
        Storage::fake('local');
        Queue::fake([CaptureInboundConversationAttachment::class]);
        config()->set('storage_quota.enabled', false);
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native', 'auto_reply_enabled' => false, 'reopen_department_menu_enabled' => false],
        ])->save();
        $binary = 'native-image-binary';
        $providerMessage = [
            'base64' => base64_encode(str_repeat($binary, 100)),
            'imageMessage' => [
                'URL' => 'https://media.example.test/native-image.jpg',
                'directPath' => '/v/t62.7118/image.enc',
                'mimetype' => 'image/jpeg',
            ],
        ];

        Http::fake(function ($request) use ($binary) {
            if ($request->url() === 'https://evolution.example.test/message/downloadmedia') {
                $this->assertArrayNotHasKey('base64', $request['message']);
                $this->assertSame('/v/t62.7118/image.enc', $request['message']['imageMessage']['directPath']);

                return Http::response([
                    'data' => ['base64' => 'data:image/jpeg;base64,'.base64_encode($binary)],
                ]);
            }

            return Http::response([], 404);
        });

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'api_key' => 'must-not-be-persisted',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-BASE64-IMAGE-001',
                    'Sender' => '5511987654321@s.whatsapp.net',
                    'PushName' => 'Cliente Native',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                    'MediaType' => 'image',
                ],
                'Message' => $providerMessage,
            ],
        ], $this->headers())->assertOk()->assertJson(['success' => true]);

        $message = ConversationMessage::query()->where('external_message_id', 'NATIVE-BASE64-IMAGE-001')->firstOrFail();
        $this->assertSame('https://media.example.test/native-image.jpg', $message->media_url);
        $this->assertFalse(str_starts_with((string) $message->media_url, 'data:'));
        $this->assertNull(data_get($message->payload, 'data.Message.base64'));
        $this->assertNull(data_get($message->payload, 'api_key'));
        $this->assertSame($providerMessage['imageMessage'], data_get($message->payload, 'data.Message.imageMessage'));
        $this->assertDatabaseCount('conversation_attachments', 0);
        Queue::assertPushed(CaptureInboundConversationAttachment::class);

        $event = DomainEvent::query()->where('type', 'message.received')->firstOrFail();
        $this->assertNull(data_get($event->payload, 'message_data.payload.data.Message.base64'));

        $job = new CaptureInboundConversationAttachment($message->id, (int) $message->organization_id);
        $job->handle(app(ConversationAttachmentService::class), app(TenantContext::class));
        $job->handle(app(ConversationAttachmentService::class), app(TenantContext::class));

        $attachment = ConversationAttachment::query()->where('conversation_message_id', $message->id)->sole();
        $usage = OrganizationStorageUsage::query()->where('organization_id', $message->organization_id)->firstOrFail();
        $this->assertSame(strlen($binary), $attachment->file_size);
        $this->assertSame(strlen($binary), (int) $usage->used_bytes);
        $this->assertSame(0, (int) $usage->reserved_bytes);
        $this->assertSame($binary, Storage::disk('local')->get($attachment->storage_path));
        $this->assertSame('captured', $message->fresh()->mediaCaptureStatus());
        $this->assertDatabaseCount('conversation_attachments', 1);
        Http::assertSentCount(1);
    }

    public function test_database_failure_log_does_not_include_inbound_media_payload(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native', 'auto_reply_enabled' => false],
        ])->save();
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER reject_inbound_message
            BEFORE INSERT ON conversation_messages
            BEGIN
                SELECT RAISE(ABORT, 'simulated database failure');
            END
        SQL);
        Log::spy();
        $encodedMedia = base64_encode(str_repeat('sensitive-binary', 100));

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-DATABASE-ERROR-001',
                    'Sender' => '5511987654321@s.whatsapp.net',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                    'MediaType' => 'image',
                ],
                'Message' => [
                    'base64' => $encodedMedia,
                    'imageMessage' => [
                        'URL' => 'https://media.example.test/failure.jpg',
                        'mimetype' => 'image/jpeg',
                    ],
                ],
            ],
        ], $this->headers())->assertStatus(500);

        Log::shouldHaveReceived('error')->once()->with(
            'Failed to process Evolution Go webhook.',
            \Mockery::on(function (array $context) use ($encodedMedia): bool {
                $serialized = json_encode($context);

                return $context['message'] === 'Database query failed while processing webhook.'
                    && ! str_contains((string) $serialized, $encodedMedia)
                    && ! str_contains((string) $serialized, 'sensitive-binary');
            }),
        );
    }

    public function test_it_processes_native_voice_note_as_audio_and_registers_the_attachment(): void
    {
        Storage::fake('local');
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => [
                'driver' => 'evolution_go_native',
                'auto_reply_enabled' => false,
            ],
        ])->save();

        Http::fake([
            'https://media.example.test/voice-note.ogg' => Http::response('ogg-audio-content', 200, [
                'Content-Type' => 'audio/ogg; codecs=opus',
            ]),
            '*' => Http::response([], 404),
        ]);

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-PTT-001',
                    'Sender' => '5511987654321@s.whatsapp.net',
                    'PushName' => 'Cliente Native',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                    'MediaType' => 'ptt',
                    'Timestamp' => now()->toIso8601String(),
                ],
                'Message' => [
                    'mediaUrl' => 'https://media.example.test/voice-note.ogg',
                    'audioMessage' => [
                        'mimetype' => 'audio/ogg; codecs=opus',
                        'ptt' => true,
                        'seconds' => 4,
                    ],
                ],
            ],
        ], $this->headers())->assertOk()->assertJson(['success' => true]);

        $message = ConversationMessage::query()
            ->where('external_message_id', 'NATIVE-PTT-001')
            ->firstOrFail();
        $attachment = ConversationAttachment::query()
            ->where('conversation_message_id', $message->id)
            ->firstOrFail();

        $this->assertSame('audio', $message->message_type);
        $this->assertSame('audio', $attachment->media_type);
        $this->assertSame('audio/ogg; codecs=opus', $attachment->mime_type);
        Storage::disk('local')->assertExists($attachment->storage_path);
    }

    public function test_native_payload_prefers_phone_jid_over_lid_and_persists_provider_identity(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native', 'auto_reply_enabled' => false],
        ])->save();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-LID-001',
                    'Sender' => '179667189428316@lid',
                    'SenderAlt' => '5517997461609@s.whatsapp.net',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                ],
                'Message' => ['conversation' => 'Ola'],
            ],
        ], $this->headers())->assertOk()->assertJson(['success' => true]);

        $contact = Contact::query()->where('organization_id', $instance->organization_id)->firstOrFail();

        $this->assertSame('5517997461609', $contact->phone);
        $this->assertSame('5517997461609@s.whatsapp.net', $contact->metadata['provider_jid'] ?? null);
    }

    public function test_native_whatsapp_channel_never_creates_a_conversation(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native'],
        ])->save();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-CHANNEL-001',
                    'Sender' => '120363172867223601@newsletter',
                    'Chat' => '120363172867223601@newsletter',
                    'SenderAlt' => '5517997461609@s.whatsapp.net',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                ],
                'Message' => ['conversation' => 'Publicacao de canal'],
            ],
        ], $this->headers())->assertOk()->assertJson([
            'success' => true,
            'ignored' => true,
            'reason' => 'channel',
        ]);

        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_native_send_uses_preserved_lid_without_reformatting_it_as_a_phone(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native'],
        ])->save();
        Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '179667189428316',
            'contact_type' => 'unknown',
            'metadata' => ['provider_jid' => '179667189428316@lid'],
        ]);

        Http::fake([
            'https://evolution.example.test/send/text' => Http::response([
                'message' => 'success',
                'data' => ['Info' => ['ID' => 'OUT-LID-001']],
            ]),
        ]);

        app(TenantContext::class)->run($instance->organization_id,
            fn () => app(EvolutionGoService::class)->sendText($instance, '179667189428316', 'Resposta'));

        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.example.test/send/text'
            && $request['number'] === '179667189428316@lid'
            && $request['formatJid'] === false
            && $request['text'] === 'Resposta');
    }

    public function test_native_send_uses_the_installed_multipart_media_contract_for_every_attachment_type(): void
    {
        Storage::fake('local');
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native'],
        ])->save();
        $department = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();
        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511999999999',
            'contact_type' => 'unknown',
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);
        $message = ConversationMessage::query()->create([
            'organization_id' => $instance->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $department->id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'contact_phone' => $contact->phone,
            'message_type' => 'document',
            'status' => 'pending',
        ]);

        Http::fake([
            'https://evolution.example.test/send/media' => Http::response([
                'message' => 'success',
                'data' => ['Info' => ['ID' => 'OUT-MEDIA-001']],
            ]),
        ]);

        $types = [
            'image' => ['image/jpeg', 'foto.jpg'],
            'document' => ['application/pdf', 'contrato.pdf'],
            'audio' => ['audio/mpeg', 'audio.mp3'],
            'video' => ['video/mp4', 'video.mp4'],
        ];

        foreach ($types as $mediaType => [$mimeType, $fileName]) {
            $path = 'whatsapp-attachments/test/'.$fileName;
            Storage::disk('local')->put($path, $mediaType.'-content');
            $attachment = ConversationAttachment::query()->create([
                'organization_id' => $instance->organization_id,
                'conversation_id' => $conversation->id,
                'conversation_message_id' => $message->id,
                'department_id' => $department->id,
                'whatsapp_instance_id' => $instance->id,
                'direction' => 'outbound',
                'media_type' => $mediaType,
                'mime_type' => $mimeType,
                'file_size' => strlen($mediaType.'-content'),
                'storage_disk' => 'local',
                'storage_path' => $path,
                'stored_name' => $fileName,
                'display_name' => $fileName,
            ]);

            $result = app(TenantContext::class)->run($instance->organization_id,
                fn () => app(EvolutionGoService::class)->sendAttachment(
                    $instance,
                    $contact->phone,
                    $attachment,
                    'Legenda'
                ));
            $this->assertSame('OUT-MEDIA-001', $result['external_message_id']);
        }

        $requests = collect(Http::recorded())
            ->map(fn (array $record) => $record[0])
            ->filter(fn ($request) => $request->url() === 'https://evolution.example.test/send/media')
            ->values();

        $this->assertCount(4, $requests);
        foreach (array_keys($types) as $index => $mediaType) {
            $request = $requests[$index];
            $this->assertStringStartsWith('multipart/form-data;', $request->header('Content-Type')[0]);
            $this->assertStringContainsString('name="file"', $request->body());
            $this->assertStringContainsString('name="type"', $request->body());
            $this->assertStringContainsString($mediaType, $request->body());
            $this->assertSame('native-instance-123', $request->header('instanceId')[0]);
        }
    }

    public function test_native_inbound_document_is_downloaded_with_the_full_provider_message(): void
    {
        Storage::fake('local');
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native', 'auto_reply_enabled' => false],
        ])->save();
        $document = [
            'documentMessage' => [
                'directPath' => '/v/t62.7119/document.enc',
                'mimetype' => 'application/pdf',
                'fileName' => 'documento.pdf',
                'fileLength' => 11,
            ],
        ];

        Http::fake(function ($request) use ($document) {
            if ($request->url() === 'https://evolution.example.test/message/downloadmedia') {
                $this->assertSame($document, $request['message']);
                $this->assertSame('native-instance-123', $request->header('instanceId')[0]);

                return Http::response([
                    'message' => 'success',
                    'data' => ['base64' => 'data:application/pdf;base64,'.base64_encode('%PDF-native')],
                ]);
            }

            return Http::response([], 404);
        });

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-DOC-001',
                    'Sender' => '5511987654321@s.whatsapp.net',
                    'PushName' => 'Cliente Native',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                    'MediaType' => 'document',
                ],
                'Message' => $document,
            ],
        ], $this->headers())->assertOk()->assertJson(['success' => true]);

        $message = ConversationMessage::query()->where('external_message_id', 'NATIVE-DOC-001')->firstOrFail();
        $attachment = $message->attachments()->firstOrFail();

        $this->assertSame('document', $message->message_type);
        $this->assertSame('application/pdf', $attachment->mime_type);
        $this->assertSame('documento.pdf', $attachment->display_name);
        $this->assertSame('%PDF-native', Storage::disk('local')->get($attachment->storage_path));
    }

    public function test_it_reconciles_outbound_message_status_from_messages_update_webhook(): void
    {
        $instance = $this->createWhatsappInstance();
        $department = Department::query()->where('organization_id', $instance->organization_id)->firstOrFail();

        $contact = Contact::query()->create([
            'organization_id' => $instance->organization_id,
            'phone' => '5511999999999',
            'contact_type' => 'unknown',
        ]);

        $conversation = Conversation::query()->create([
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'open',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);

        $message = ConversationMessage::query()->create([
            'organization_id' => $instance->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $instance->id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'contact_phone' => $contact->phone,
            'message_type' => 'text',
            'body' => 'Mensagem enviada com atraso de retorno.',
            'status' => 'failed',
            'payload' => [
                'source' => 'auto_reply',
                'send_error' => [
                    'message' => 'Timeout local.',
                ],
            ],
            'sent_at' => now()->subSeconds(15),
        ]);

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'messages.update',
            'instance' => $instance->instance_key,
            'data' => [
                'key' => [
                    'id' => 'EVO-ACK-001',
                    'remoteJid' => '5511999999999@s.whatsapp.net',
                    'fromMe' => true,
                ],
                'status' => 'DELIVERY_ACK',
                'messageId' => 'provider-message-001',
            ],
        ], $this->headers())->assertOk()
            ->assertJson([
                'success' => true,
                'updated' => true,
                'message_id' => $message->id,
            ]);

        $message->refresh();

        $this->assertSame('sent', $message->status);
        $this->assertSame('EVO-ACK-001', $message->external_message_id);
        $this->assertNotNull($message->delivered_at);
        $this->assertSame('DELIVERY_ACK', $message->payload['send_update']['provider_status']);
        $this->assertSame('provider-message-001', $message->payload['send_update']['provider_message_id']);
    }

    public function test_it_returns_not_found_for_unknown_instance(): void
    {
        $this->postJson('/webhooks/evolution-go', $this->payload([
            'instance' => 'missing-instance',
        ]), $this->headers())->assertNotFound()
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_it_rejects_requests_without_a_valid_webhook_secret(): void
    {
        $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go', $this->payload())
            ->assertUnauthorized()
            ->assertJson([
                'success' => false,
            ]);
    }

    public function test_it_accepts_webhook_authenticated_by_payload_api_key(): void
    {
        $instance = $this->createWhatsappInstance();

        Http::fake([
            'https://evolution.example.test/message/sendText/school-main' => Http::response([
                'key' => ['id' => 'AUTO-APIKEY'],
            ]),
        ]);

        $payload = $this->payload([
            'messageId' => 'MSG-APIKEY-001',
            'body' => 'Mensagem autenticada pela apikey.',
        ]);
        $payload['apikey'] = 'secret';

        $this->postJson('/webhooks/evolution-go', $payload)
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'MSG-APIKEY-001',
            'direction' => 'inbound',
            'status' => 'received',
        ]);
    }

    public function test_it_accepts_native_webhook_authenticated_by_instance_token(): void
    {
        $instance = $this->createWhatsappInstance();
        $instance->forceFill([
            'remote_instance_id' => 'native-instance-123',
            'settings' => ['driver' => 'evolution_go_native', 'auto_reply_enabled' => false],
        ])->save();

        $this->postJson('/webhooks/evolution-go', [
            'event' => 'Message',
            'instanceId' => 'native-instance-123',
            'instanceName' => $instance->instance_key,
            'instanceToken' => 'secret',
            'data' => [
                'Info' => [
                    'ID' => 'NATIVE-TOKEN-001',
                    'Sender' => '5511987654321@s.whatsapp.net',
                    'PushName' => 'Cliente Native',
                    'IsFromMe' => false,
                    'IsGroup' => false,
                ],
                'Message' => ['conversation' => 'Webhook nativo autenticado.'],
            ],
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'external_message_id' => 'NATIVE-TOKEN-001',
            'direction' => 'inbound',
            'status' => 'received',
        ]);
    }

    public function test_it_returns_service_unavailable_when_webhook_secret_is_missing(): void
    {
        config()->set('services.evolution_go.webhook_secret', null);
        $this->createWhatsappInstance();

        $this->postJson('/webhooks/evolution-go', $this->payload(), $this->headers())
            ->assertStatus(503)
            ->assertJson([
                'success' => false,
            ]);
    }

    private function createWhatsappInstance(): WhatsappInstance
    {
        $organization = Organization::query()->create([
            'name' => 'Portal Escolar',
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);

        Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Secretaria',
            'slug' => 'secretaria',
            'is_default' => true,
            'is_active' => true,
            'is_public_entry' => true,
            'sort_order' => 1,
        ]);

        return WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Escola Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'school-main',
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'secret',
            'status' => 'connected',
            'is_active' => true,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        $phone = $overrides['phone'] ?? '5511999999999';

        return [
            'instance' => $overrides['instance'] ?? 'school-main',
            'data' => [
                'key' => [
                    'id' => $overrides['messageId'] ?? 'MSG-001',
                    'remoteJid' => $overrides['remoteJid'] ?? $phone.'@s.whatsapp.net',
                    'fromMe' => $overrides['fromMe'] ?? false,
                ],
                'pushName' => 'Maria Silva',
                'message' => [
                    'conversation' => $overrides['body'] ?? 'Ola.',
                ],
            ],
        ];
    }

    private function headers(): array
    {
        return [
            'X-Webhook-Secret' => 'test-webhook-secret',
        ];
    }
}
