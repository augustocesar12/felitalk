<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CloudApiWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_verifies_the_cloud_api_webhook(): void
    {
        $this->createWhatsappCloudInstance();

        $this->get('/webhooks/whatsapp-cloud-api?hub.mode=subscribe&hub.verify_token=verify-token&hub.challenge=challenge-123')
            ->assertOk()
            ->assertSee('challenge-123');
    }

    public function test_it_receives_an_inbound_cloud_api_message_and_creates_support_records(): void
    {
        $instance = $this->createWhatsappCloudInstance();

        Http::fake();

        $this->postJson('/webhooks/whatsapp-cloud-api', $this->payload())
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('conversations', [
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'origin' => 'whatsapp',
        ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'external_message_id' => 'wamid.HBgLMTIzNDU2Nzg5MA==',
            'direction' => 'inbound',
            'status' => 'received',
        ]);
    }

    public function test_it_treats_a_repeated_cloud_api_delivery_as_idempotent(): void
    {
        $instance = $this->createWhatsappCloudInstance();

        Http::fake();

        $this->postJson('/webhooks/whatsapp-cloud-api', $this->payload())
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->postJson('/webhooks/whatsapp-cloud-api', $this->payload())
            ->assertOk()
            ->assertJson([
                'success' => true,
                'duplicate' => true,
            ]);

        $this->assertSame(1, ConversationMessage::query()
            ->where('organization_id', $instance->organization_id)
            ->where('whatsapp_instance_id', $instance->id)
            ->where('external_message_id', 'wamid.HBgLMTIzNDU2Nzg5MA==')
            ->count());
    }

    public function test_it_extracts_interactive_reply_text_from_cloud_api_message(): void
    {
        $instance = $this->createWhatsappCloudInstance();

        Http::fake();

        $this->postJson('/webhooks/whatsapp-cloud-api', $this->interactivePayload())
            ->assertOk()
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('conversation_messages', [
            'organization_id' => $instance->organization_id,
            'whatsapp_instance_id' => $instance->id,
            'external_message_id' => 'wamid.interactive.001',
            'direction' => 'inbound',
            'message_type' => 'text',
            'body' => 'Ver produtos',
        ]);
    }

    public function test_it_reconciles_outbound_message_status_from_cloud_api_webhook(): void
    {
        $instance = $this->createWhatsappCloudInstance();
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
            'body' => 'Mensagem enviada via cloud.',
            'status' => 'failed',
            'external_message_id' => 'wamid.outbound.001',
            'payload' => [
                'source' => 'auto_reply',
                'send_error' => [
                    'message' => 'Timeout local.',
                ],
            ],
            'sent_at' => now()->subSeconds(15),
        ]);

        $this->postJson('/webhooks/whatsapp-cloud-api', $this->statusPayload())
            ->assertOk()
            ->assertJson([
                'success' => true,
                'updated' => true,
                'message_id' => $message->id,
            ]);

        $message->refresh();

        $this->assertSame('sent', $message->status);
        $this->assertNotNull($message->delivered_at);
        $this->assertSame('DELIVERY_ACK', $message->payload['send_update']['provider_status']);
        $this->assertSame('wamid.outbound.001', $message->payload['send_update']['provider_message_id']);
    }

    private function createWhatsappCloudInstance(): WhatsappInstance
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
            'name' => 'Escola Cloud',
            'provider' => 'whatsapp_cloud_api',
            'instance_key' => 'cloud-main',
            'base_url' => 'https://graph.facebook.com',
            'api_key' => '',
            'status' => 'connected',
            'is_active' => true,
            'settings' => [
                'cloud_api_access_token' => 'cloud-access-token',
                'cloud_api_phone_number_id' => '1234567890',
                'cloud_api_verify_token' => 'verify-token',
                'cloud_api_version' => 'v23.0',
            ],
        ]);
    }

    private function payload(): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => [
                            'phone_number_id' => '1234567890',
                        ],
                        'contacts' => [[
                            'profile' => [
                                'name' => 'Maria Silva',
                            ],
                            'wa_id' => '5511999999999',
                        ]],
                        'messages' => [[
                            'from' => '5511999999999',
                            'id' => 'wamid.HBgLMTIzNDU2Nzg5MA==',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'text',
                            'text' => [
                                'body' => 'Ola.',
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function statusPayload(): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => [
                            'phone_number_id' => '1234567890',
                        ],
                        'statuses' => [[
                            'id' => 'wamid.outbound.001',
                            'status' => 'delivered',
                            'recipient_id' => '5511999999999',
                            'timestamp' => (string) now()->timestamp,
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function interactivePayload(): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => [
                            'phone_number_id' => '1234567890',
                        ],
                        'contacts' => [[
                            'profile' => [
                                'name' => 'Maria Silva',
                            ],
                            'wa_id' => '5511999999999',
                        ]],
                        'messages' => [[
                            'from' => '5511999999999',
                            'id' => 'wamid.interactive.001',
                            'timestamp' => (string) now()->timestamp,
                            'type' => 'interactive',
                            'interactive' => [
                                'type' => 'button_reply',
                                'button_reply' => [
                                    'id' => 'products',
                                    'title' => 'Ver produtos',
                                ],
                            ],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}
