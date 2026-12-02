<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\MessageService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    public function test_post_requires_signature_and_a_configured_secret_even_in_production(): void
    {
        $instance = $this->createWhatsappCloudInstance();
        $body = json_encode($this->payload(), JSON_UNESCAPED_SLASHES);

        $this->call('POST', '/webhooks/whatsapp-cloud-api', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertUnauthorized();
        $this->call('POST', '/webhooks/whatsapp-cloud-api', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.str_repeat('0', 64),
        ], $body)->assertUnauthorized();

        $settings = $instance->settings;
        unset($settings['cloud_api_app_secret']);
        $instance->update(['settings' => $settings]);
        Log::spy();
        $this->app['env'] = 'production';
        $this->postSigned($this->payload())->assertUnauthorized();
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $message === 'Meta webhook signature verification is not configured.'
            && ! str_contains(json_encode($context), 'app-secret')
        )->once();
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_unknown_meta_channel_does_not_create_domain_records(): void
    {
        $this->createWhatsappCloudInstance();
        $payload = $this->payload();
        $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'unknown';
        $this->postSigned($payload)->assertNotFound();
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_unsupported_meta_change_is_acknowledged_only_after_signature_verification(): void
    {
        $this->createWhatsappCloudInstance();
        $payload = $this->payload();
        unset($payload['entry'][0]['changes'][0]['value']['messages']);
        $this->postSigned($payload)->assertOk()->assertJsonPath('reason', 'unsupported_event');
        $this->postJson('/webhooks/whatsapp-cloud-api', $payload)->assertUnauthorized();
    }

    public function test_coexistence_changes_without_phone_metadata_are_authenticated_by_waba(): void
    {
        $instance = $this->createWhatsappCloudInstance();
        $settings = $instance->settings;
        $settings['cloud_api_business_account_id'] = '445566778899';
        $instance->update(['settings' => $settings]);

        foreach (['smb_message_echoes', 'history', 'smb_app_state_sync'] as $field) {
            $payload = [
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'id' => '445566778899',
                    'changes' => [['field' => $field, 'value' => [$field => [['id' => 'event-1']]]]],
                ]],
            ];
            $this->postSigned($payload)->assertOk()->assertJsonPath('reason', 'unsupported_event');
            $this->postJson('/webhooks/whatsapp-cloud-api', $payload)->assertUnauthorized();
        }
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_batches_process_every_entry_change_message_and_status_with_duplicates(): void
    {
        $instance = $this->createWhatsappCloudInstance();
        Http::fake();
        $payload = $this->payload();
        $value = $payload['entry'][0]['changes'][0]['value'];
        $second = $value['messages'][0];
        $second['id'] = 'wamid.batch.002';
        $third = $value['messages'][0];
        $third['id'] = 'wamid.batch.003';
        $payload['entry'][0]['changes'][0]['value']['messages'] = [$value['messages'][0], $value['messages'][0], $second];
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [[
            'id' => 'wamid.unknown.1', 'status' => 'sent', 'recipient_id' => '5511999999999',
        ], [
            'id' => 'wamid.unknown.2', 'status' => 'delivered', 'recipient_id' => '5511999999999',
        ]];
        $payload['entry'][0]['changes'][] = ['value' => array_merge($value, ['messages' => [$third]])];
        $fourth = $third;
        $fourth['id'] = 'wamid.batch.004';
        $payload['entry'][] = ['changes' => [['value' => array_merge($value, ['messages' => [$fourth]])]]];

        $this->postSigned($payload)->assertOk()->assertJsonPath('results.1.duplicate', true);
        $this->assertSame(4, ConversationMessage::query()->where('organization_id', $instance->organization_id)
            ->where('direction', 'inbound')->count());
    }

    public function test_operational_entitlement_is_checked_before_creating_inbound_records(): void
    {
        $instance = $this->createWhatsappCloudInstance();
        $organization = $instance->organization;
        $organization->update(['settings' => ['feature_entitlements' => ['attendance' => false]]]);
        Http::fake();

        $this->postSigned($this->payload())->assertOk()->assertJsonPath('reason', 'entitlement_denied');
        $this->assertDatabaseCount('contacts', 0);
        $this->assertDatabaseCount('conversations', 0);
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('domain_events', 0);
    }

    public function test_missing_meta_provider_entitlement_is_denied_independently_of_attendance(): void
    {
        $instance = $this->createWhatsappCloudInstance();
        $instance->organization->update(['licensing_status' => 'licensed',
            'settings' => ['feature_entitlements' => ['attendance' => true]]]);
        $this->postSigned($this->payload())->assertOk()->assertJsonPath('reason', 'entitlement_denied');
        $this->assertDatabaseCount('conversation_messages', 0);
    }

    public function test_unique_collision_is_acknowledged_only_when_the_expected_message_now_exists(): void
    {
        $this->createWhatsappCloudInstance();
        $messages = \Mockery::mock(MessageService::class)->makePartial();
        $messages->shouldReceive('isDuplicate')->twice()->andReturn(false, true);
        $messages->shouldReceive('createInboundMessage')->once()->andThrow(
            new UniqueConstraintViolationException('sqlite', 'insert into conversation_messages', [],
                new \PDOException('unique constraint failed'))
        );
        $this->app->instance(MessageService::class, $messages);

        $this->postSigned($this->payload())->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_it_receives_an_inbound_cloud_api_message_and_creates_support_records(): void
    {
        $instance = $this->createWhatsappCloudInstance();

        Http::fake();

        $this->postSigned($this->payload())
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

        $this->postSigned($this->payload())
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->postSigned($this->payload())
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

        $this->postSigned($this->interactivePayload())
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
        $message = ConversationMessage::query()->where('external_message_id', 'wamid.interactive.001')->sole();
        $this->assertSame('products', data_get($message->payload, 'interactive_reply.id'));
        $this->assertSame('Ver produtos', data_get($message->payload, 'interactive_reply.title'));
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

        $this->postSigned($this->statusPayload())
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
                'cloud_api_app_secret' => 'app-secret',
                'cloud_api_version' => 'v23.0',
            ],
        ]);
    }

    private function postSigned(array $payload)
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->call('POST', '/webhooks/whatsapp-cloud-api', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'app-secret'),
        ], $json);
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
