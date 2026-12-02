<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\MessageService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MessageReplyContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['event_engine.enabled' => false]);
        Http::preventStrayRequests();
    }

    public function test_panel_reply_is_persisted_and_sent_to_legacy_evolution(): void
    {
        [$conversation, $user] = $this->fixture('evolution_go');
        $quoted = $this->inbound($conversation, 'evo-inbound-1', 'Pode verificar esta informação?');
        Http::fake(['https://evolution.example.test/message/sendText/main' => Http::response([
            'key' => ['id' => 'evo-outbound-1'],
        ])]);

        $this->actingAs($user)->postJson("/conversations/{$conversation->id}/messages", [
            'body' => 'Sim, vou verificar.',
            'reply_to_message_id' => $quoted->id,
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath(
            'message.html',
            fn (string $html): bool => str_contains($html, 'Pode verificar esta informação?')
        );

        $sent = ConversationMessage::query()->where('direction', 'outbound')->sole();
        $this->assertSame($quoted->id, $sent->reply_to_message_id);
        $this->assertSame('evo-inbound-1', $sent->reply_to_external_message_id);
        $this->assertSame('Pode verificar esta informação?', $sent->payload['reply_context']['body']);
        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.example.test/message/sendText/main'
            && data_get($request->data(), 'quoted.key.id') === 'evo-inbound-1'
            && data_get($request->data(), 'quoted.message.conversation') === 'Pode verificar esta informação?');
    }

    public function test_native_evolution_and_meta_receive_their_provider_specific_reply_context(): void
    {
        [$conversation] = $this->fixture('evolution_go', ['driver' => 'evolution_go_native']);
        Http::fake(['https://evolution.example.test/send/text' => Http::response(['data' => ['Info' => ['ID' => 'native-1']]])]);

        app(TenantContext::class)->run($conversation->organization, fn () => app(EvolutionGoService::class)->sendText(
            $conversation->whatsappInstance, $conversation->contact->phone, 'Resposta', 'quoted-native-1',
            '5511999999999@s.whatsapp.net', 'Original'
        ));

        Http::assertSent(fn ($request) => data_get($request->data(), 'quoted.messageId') === 'quoted-native-1'
            && data_get($request->data(), 'quoted.participant') === '5511999999999@s.whatsapp.net');

        [$metaConversation] = $this->fixture('whatsapp_cloud_api');
        Http::fake(['https://graph.facebook.com/v23.0/123456/messages' => Http::response([
            'messages' => [['id' => 'wamid.meta.outbound']],
        ])]);

        app(TenantContext::class)->run($metaConversation->organization, fn () => app(WhatsAppCloudApiService::class)->sendText(
            $metaConversation->whatsappInstance, $metaConversation->contact->phone, 'Resposta Meta', 'wamid.meta.original'
        ));

        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/123456/messages'
            && data_get($request->data(), 'context.message_id') === 'wamid.meta.original');
    }

    public function test_meta_and_native_evolution_send_versioned_quick_reply_buttons(): void
    {
        [$metaConversation] = $this->fixture('whatsapp_cloud_api');
        Http::fake(['https://graph.facebook.com/v23.0/123456/messages' => Http::response([
            'messages' => [['id' => 'wamid.meta.buttons']],
        ])]);

        app(TenantContext::class)->run($metaConversation->organization, fn () => app(WhatsAppCloudApiService::class)->sendQuickReplies(
            $metaConversation->whatsappInstance,
            $metaConversation->contact->phone,
            'Qual data você prefere?',
            [
                ['id' => 'guided:date:4:today', 'title' => 'Hoje'],
                ['id' => 'guided:date:4:tomorrow', 'title' => 'Amanhã'],
                ['id' => 'guided:date:4:day-after-tomorrow', 'title' => 'Depois de amanhã'],
            ],
        ));

        Http::assertSent(fn ($request) => $request->url() === 'https://graph.facebook.com/v23.0/123456/messages'
            && $request['type'] === 'interactive'
            && data_get($request->data(), 'interactive.type') === 'button'
            && data_get($request->data(), 'interactive.action.buttons.1.reply.id') === 'guided:date:4:tomorrow');

        [$evolutionConversation] = $this->fixture('evolution_go', ['driver' => 'evolution_go_native']);
        Http::fake(['https://evolution.example.test/send/button' => Http::response([
            'data' => ['Info' => ['ID' => 'evolution-buttons']],
        ])]);

        app(TenantContext::class)->run($evolutionConversation->organization, fn () => app(EvolutionGoService::class)->sendQuickReplies(
            $evolutionConversation->whatsappInstance,
            $evolutionConversation->contact->phone,
            'Confirma o horário?',
            [
                ['id' => 'guided:confirm:8:confirm', 'title' => 'Confirmar'],
                ['id' => 'guided:confirm:8:cancel', 'title' => 'Cancelar'],
            ],
        ));

        Http::assertSent(fn ($request) => $request->url() === 'https://evolution.example.test/send/button'
            && data_get($request->data(), 'buttons.0.type') === 'reply'
            && data_get($request->data(), 'buttons.0.id') === 'guided:confirm:8:confirm'
            && data_get($request->data(), 'buttons.1.displayText') === 'Cancelar');
    }

    public function test_provider_parsers_preserve_interactive_reply_identifiers(): void
    {
        $meta = app(WhatsAppCloudApiService::class)->parseIncomingMessage([
            'entry' => [['changes' => [['value' => [
                'metadata' => ['phone_number_id' => '123456'],
                'messages' => [[
                    'from' => '5511999999999',
                    'id' => 'wamid.button',
                    'type' => 'interactive',
                    'interactive' => ['button_reply' => [
                        'id' => 'guided:date:4:tomorrow',
                        'title' => 'Amanhã',
                    ]],
                ]],
            ]]]]],
        ]);
        $this->assertSame('guided:date:4:tomorrow', $meta['interactive_reply_id']);
        $this->assertSame('Amanhã', $meta['interactive_reply_title']);

        $evolution = app(EvolutionGoService::class)->parseIncomingMessage([
            'event' => 'ButtonClick',
            'instanceId' => 'main',
            'data' => [
                'messageId' => 'evo-button',
                'from' => '5511999999999@s.whatsapp.net',
                'buttonId' => 'guided:slot:7:choice-2',
                'buttonText' => '14:30',
                'timestamp' => now()->timestamp,
            ],
        ]);
        $this->assertSame('guided:slot:7:choice-2', $evolution['interactive_reply_id']);
        $this->assertSame('14:30', $evolution['interactive_reply_title']);
    }

    public function test_inbound_reply_is_linked_to_local_message_without_cross_tenant_lookup(): void
    {
        [$conversation] = $this->fixture('evolution_go');
        $quoted = $this->inbound($conversation, 'provider-original', 'Mensagem original');

        $reply = app(MessageService::class)->createInboundMessage($conversation, [
            'external_message_id' => 'provider-reply',
            'reply_to_external_message_id' => 'provider-original',
            'reply_to_participant' => '5511999999999@s.whatsapp.net',
            'reply_to_body' => 'Mensagem original',
            'phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Resposta do cliente',
            'media_url' => null,
            'media_mime_type' => null,
            'received_at' => now(),
            'payload' => [],
        ]);

        $this->assertSame($quoted->id, $reply->reply_to_message_id);
        $this->assertSame('provider-original', $reply->reply_to_external_message_id);

        [$otherConversation] = $this->fixture('evolution_go');
        $foreign = app(MessageService::class)->createInboundMessage($otherConversation, [
            'external_message_id' => 'foreign-reply',
            'reply_to_external_message_id' => 'provider-original',
            'phone' => $otherConversation->contact->phone,
            'message_type' => 'text',
            'body' => 'Outra resposta',
            'media_url' => null,
            'media_mime_type' => null,
            'received_at' => now(),
            'payload' => [],
        ]);

        $this->assertNull($foreign->reply_to_message_id);
    }

    public function test_provider_parsers_extract_inbound_reply_context(): void
    {
        $meta = app(WhatsAppCloudApiService::class)->parseIncomingMessage([
            'entry' => [['changes' => [['value' => [
                'metadata' => ['phone_number_id' => '123456'],
                'contacts' => [['profile' => ['name' => 'Cliente']]],
                'messages' => [[
                    'from' => '5511999999999',
                    'id' => 'wamid.reply',
                    'type' => 'text',
                    'context' => ['id' => 'wamid.original', 'from' => '5511888888888'],
                    'text' => ['body' => 'Resposta'],
                ]],
            ]]]]],
        ]);
        $this->assertSame('wamid.original', $meta['reply_to_external_message_id']);
        $this->assertSame('5511888888888', $meta['reply_to_participant']);

        $evolution = app(EvolutionGoService::class)->parseIncomingMessage([
            'instance' => 'main',
            'data' => [
                'key' => ['id' => 'evo-reply', 'remoteJid' => '5511999999999@s.whatsapp.net'],
                'message' => ['extendedTextMessage' => [
                    'text' => 'Resposta',
                    'contextInfo' => [
                        'stanzaId' => 'evo-original',
                        'participant' => '5511888888888@s.whatsapp.net',
                        'quotedMessage' => ['conversation' => 'Mensagem original'],
                    ],
                ]],
            ],
        ]);
        $this->assertSame('evo-original', $evolution['reply_to_external_message_id']);
        $this->assertSame('5511888888888@s.whatsapp.net', $evolution['reply_to_participant']);
        $this->assertSame('Mensagem original', $evolution['reply_to_body']);
    }

    public function test_user_cannot_quote_a_message_from_another_tenant(): void
    {
        [$conversation, $user] = $this->fixture('evolution_go');
        [$otherConversation] = $this->fixture('evolution_go');
        $foreign = $this->inbound($otherConversation, 'foreign-message', 'Segredo de outro tenant');

        $this->actingAs($user)->postJson("/conversations/{$conversation->id}/messages", [
            'body' => 'Tentativa inválida',
            'reply_to_message_id' => $foreign->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('reply_to_message_id');

        $this->assertDatabaseMissing('conversation_messages', [
            'conversation_id' => $conversation->id,
            'direction' => 'outbound',
        ]);
        Http::assertNothingSent();
    }

    /** @return array{0:Conversation,1:User} */
    private function fixture(string $provider, array $settings = []): array
    {
        $organization = Organization::query()->create([
            'name' => 'Tenant '.Organization::query()->count(),
            'timezone' => 'America/Sao_Paulo',
            'is_active' => true,
        ]);
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento-'.$organization->id,
            'is_default' => true,
            'is_active' => true,
        ]);
        $providerSettings = $provider === 'whatsapp_cloud_api'
            ? [
                'cloud_api_access_token' => 'meta-token',
                'cloud_api_phone_number_id' => '123456',
                'cloud_api_version' => 'v23.0',
            ]
            : $settings;
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => $provider,
            'instance_key' => 'main',
            'remote_instance_id' => 'remote-'.$organization->id,
            'base_url' => $provider === 'whatsapp_cloud_api' ? 'https://graph.facebook.com' : 'https://evolution.example.test',
            'api_key' => $provider === 'whatsapp_cloud_api' ? '' : 'secret',
            'settings' => $providerSettings,
            'status' => 'connected',
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Cliente',
            'phone' => '551199999'.str_pad((string) $organization->id, 4, '0', STR_PAD_LEFT),
            'is_active' => true,
        ]);
        $conversation = Conversation::query()->create([
            'organization_id' => $organization->id,
            'contact_id' => $contact->id,
            'whatsapp_instance_id' => $instance->id,
            'current_department_id' => $department->id,
            'origin' => 'whatsapp',
            'status' => 'open',
            'opened_at' => now(),
        ]);
        $user = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => User::ROLE_ADMIN,
            'name' => 'Atendente',
        ]);

        return [$conversation->load(['contact', 'whatsappInstance']), $user];
    }

    private function inbound(Conversation $conversation, string $externalId, string $body): ConversationMessage
    {
        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'external_message_id' => $externalId,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'text',
            'body' => $body,
            'status' => 'received',
            'payload' => ['provider_jid' => $conversation->contact->phone.'@s.whatsapp.net'],
            'received_at' => now(),
        ]);
    }
}
