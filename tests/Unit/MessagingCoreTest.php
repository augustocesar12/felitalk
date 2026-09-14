<?php

namespace Tests\Unit;

use App\Services\Messaging\Adapters\EvolutionAdapter;
use App\Services\Messaging\Adapters\MetaCloudApiAdapter;
use App\Services\Messaging\CanonicalMessageType;
use App\Services\Messaging\MessagingProviderRegistry;
use App\Services\Messaging\ProviderMessageResult;
use InvalidArgumentException;
use Tests\TestCase;

class MessagingCoreTest extends TestCase
{
    public function test_registry_resolves_configured_provider_keys_and_compatibility_aliases(): void
    {
        $registry = app(MessagingProviderRegistry::class);

        $this->assertSame(['evolution_go', 'whatsapp_cloud_api'], $registry->keys());
        $this->assertInstanceOf(EvolutionAdapter::class, $registry->get('evolution'));
        $this->assertInstanceOf(MetaCloudApiAdapter::class, $registry->get('meta'));

        $this->expectException(InvalidArgumentException::class);
        $registry->get('not-configured');
    }

    public function test_meta_adapter_exposes_canonical_interactive_type_without_breaking_legacy_shape(): void
    {
        $message = app(MessagingProviderRegistry::class)->get('whatsapp_cloud_api')->parseInbound([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => 'phone-id'],
                        'contacts' => [['profile' => ['name' => 'Maria']]],
                        'messages' => [[
                            'from' => '+55 (11) 99999-9999',
                            'id' => 'wamid.interactive',
                            'type' => 'interactive',
                            'interactive' => ['button_reply' => ['title' => 'Quero atendimento']],
                        ]],
                    ],
                ]],
            ]],
        ]);

        $this->assertSame(CanonicalMessageType::Interactive, $message->type);
        $this->assertSame('5511999999999', $message->identity);
        $this->assertSame('Quero atendimento', $message->content);
        $this->assertSame('text', $message->toLegacyArray()['message_type']);
    }

    public function test_evolution_adapter_parses_existing_payload_into_canonical_dto(): void
    {
        $message = app(MessagingProviderRegistry::class)->get('evolution_go')->parseInbound([
            'instance' => 'main',
            'data' => [
                'key' => ['id' => 'MSG-1', 'remoteJid' => '5511987654321@s.whatsapp.net'],
                'pushName' => 'Cliente',
                'message' => ['conversation' => 'Ola'],
            ],
        ]);

        $this->assertSame('evolution_go', $message->provider);
        $this->assertSame('main', $message->providerInstance);
        $this->assertSame(CanonicalMessageType::Text, $message->type);
        $this->assertSame('MSG-1', $message->providerMessageId);
    }

    public function test_provider_result_keeps_legacy_transport_metadata(): void
    {
        $result = ProviderMessageResult::fromLegacy([
            'ok' => true,
            'status' => 200,
            'external_message_id' => 'provider-123',
            'body' => ['accepted' => true],
            'timeout_seconds' => 30,
        ])->toArray();

        $this->assertTrue($result['ok']);
        $this->assertSame('provider-123', $result['external_message_id']);
        $this->assertSame(30, $result['timeout_seconds']);
    }
}
