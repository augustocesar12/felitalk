<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\User;
use App\Models\WhatsappInstance;
use App\Services\Storage\TemporaryAttachmentLinkService;
use App\Services\WhatsApp\ConversationAttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TemporaryAttachmentLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_temporary_link_validation_is_opt_in_and_preserves_fiscal_checks(): void
    {
        $conversation = $this->createConversation('Link pilot');
        config()->set('attachments.disk', 'r2');
        config()->set('app.url', 'https://example.test');
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        $meta = new WhatsappInstance(['provider' => 'whatsapp_cloud_api', 'organization_id' => $conversation->organization_id]);
        $service = app(ConversationAttachmentService::class);
        $valid = UploadedFile::fake()->createWithContent('nota.xml', '<NFe/>');
        $service->validateUploadedAttachment($valid, 'attachment', $meta, true);
        $this->assertStringContainsString('.xml', $service->inputAcceptAttribute($meta, true));
        $this->assertStringNotContainsString('.xml', $service->inputAcceptAttribute($meta));

        foreach ([
            [UploadedFile::fake()->createWithContent('nota.xml', '<NFe>'), true],
            [UploadedFile::fake()->createWithContent('cert.pfx', 'synthetic'), true],
            [$valid, false],
        ] as [$file, $allow]) {
            try {
                $service->validateUploadedAttachment($file, 'attachment', $meta, $allow);
                $this->fail('Invalid or non-opt-in upload accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('attachment', $exception->errors());
            }
        }
    }

    public function test_json_and_xml_are_selectable_and_validated_for_supported_delivery(): void
    {
        $conversation = $this->createConversation('JSON and XML');
        config()->set('attachments.disk', 'r2');
        config()->set('app.url', 'https://example.test');
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        $meta = new WhatsappInstance(['provider' => 'whatsapp_cloud_api', 'organization_id' => $conversation->organization_id]);
        $evolution = new WhatsappInstance(['provider' => 'evolution_go', 'organization_id' => $conversation->organization_id]);
        $service = app(ConversationAttachmentService::class);
        $links = app(TemporaryAttachmentLinkService::class);

        foreach (['dados.json' => '{"tipo":"teste","itens":[1,2]}', 'nota.xml' => '<NFe/>'] as $name => $bytes) {
            $file = UploadedFile::fake()->createWithContent($name, $bytes);
            $extension = '.'.pathinfo($name, PATHINFO_EXTENSION);
            $this->assertStringContainsString($extension, $service->inputAcceptAttribute($evolution));
            $this->assertStringContainsString($extension, $service->inputAcceptAttribute($meta, true));
            $this->assertStringNotContainsString($extension, $service->inputAcceptAttribute($meta));
            $service->validateUploadedAttachment($file, 'attachment', $evolution);
            $service->validateUploadedAttachment($file, 'attachment', $meta, true);
            $this->assertTrue($links->requiredFor($file, $meta));
            $this->assertTrue($links->requiredFor($file, $evolution));
        }

        foreach ([
            UploadedFile::fake()->createWithContent('dados.json', '{"incompleto":'),
            UploadedFile::fake()->createWithContent('dados.json', '<html>teste</html>'),
            UploadedFile::fake()->createWithContent('dados.json', '{"chave":"-----BEGIN PRIVATE KEY----- fixture"}'),
        ] as $invalid) {
            try {
                $service->validateUploadedAttachment($invalid, 'attachment', $meta, true);
                $this->fail('Invalid JSON accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('attachment', $exception->errors());
            }
        }

        $csv = UploadedFile::fake()->createWithContent('dados.csv', "id,nome\n1,Teste\n");
        $this->assertFalse($links->requiredFor($csv, $evolution));
        $this->assertTrue($links->requiredFor($csv, $meta));
        $pdf = UploadedFile::fake()->create('documento.pdf', 1, 'application/pdf');
        $this->assertFalse($links->requiredFor($pdf, $evolution));
        $this->assertFalse($links->requiredFor($pdf, $meta));

        config()->set('attachments.temporary_links.organizations', '');
        $this->assertFalse($links->supports($evolution));
        $this->assertFalse($links->requiredFor(UploadedFile::fake()->createWithContent('nota.xml', '<NFe/>'), $evolution));
        $this->assertStringNotContainsString('.json', $service->inputAcceptAttribute($meta, true));
        $this->assertStringNotContainsString('.xml', $service->inputAcceptAttribute($meta, true));
    }

    public function test_json_temporary_link_preserves_document_and_resolves(): void
    {
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        config()->set('app.url', 'https://example.test');
        $conversation = $this->createConversation('JSON link');
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        config()->set('storage_quota.enabled', true);
        $resolver = $this->mock(StorageQuotaResolver::class);
        $resolver->shouldReceive('quotaBytes')->andReturn(1024 * 1024);
        $bytes = '{"documento":"teste","valor":123}';
        $attachment = $this->storedAttachment($conversation, $bytes);
        $attachment->message->forceFill(['direction' => 'outbound', 'sender_type' => 'attendant'])->save();
        $attachment->forceFill(['direction' => 'outbound', 'original_name' => 'dados.json', 'display_name' => 'dados.json', 'mime_type' => 'application/json'])->save();
        $links = app(TemporaryAttachmentLinkService::class);
        $token = parse_url($links->issue($attachment), PHP_URL_FRAGMENT);

        $this->assertSame($attachment->id, $links->resolve($token)?->id);
        $this->assertSame($bytes, Storage::disk('r2')->get($attachment->storage_path));
        $this->assertSame('dados.json', $links->resolve($token)?->display_name);
    }

    public function test_temporary_link_is_opaque_expires_and_is_disabled_with_pilot(): void
    {
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        config()->set('app.url', 'https://example.test');
        $conversation = $this->createConversation('Temporary link');
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        config()->set('storage_quota.enabled', true);
        $resolver = $this->mock(StorageQuotaResolver::class);
        $resolver->shouldReceive('quotaBytes')->andReturn(1024 * 1024);
        $attachment = $this->storedAttachment($conversation, '<NFe/>');
        $attachment->message->forceFill(['direction' => 'outbound', 'sender_type' => 'attendant'])->save();
        $attachment->forceFill(['direction' => 'outbound', 'original_name' => 'nota.xml', 'display_name' => 'nota.xml', 'mime_type' => 'application/xml'])->save();
        $links = app(TemporaryAttachmentLinkService::class);
        $url = $links->issue($attachment);
        $token = parse_url($url, PHP_URL_FRAGMENT);
        $this->assertSame(48, strlen($token));
        $this->assertSame(hash('sha256', $token), $attachment->fresh()->temporary_link_digest);
        $this->assertSame($attachment->id, $links->resolve($token)?->id);
        $this->assertNull($links->resolve(str_repeat('0', 48)));
        config()->set('attachments.temporary_links.organizations', '');
        $this->assertNull($links->resolve($token));
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        $attachment->forceFill(['temporary_link_expires_at' => now()->subSecond()])->save();
        $this->assertNull($links->resolve($token));
    }

    public function test_evolution_sends_xml_and_json_as_text_links_and_keeps_pdf_native(): void
    {
        Storage::fake('r2');
        config([
            'attachments.disk' => 'r2',
            'app.url' => 'https://example.test',
            'event_engine.enabled' => false,
            'storage_quota.enabled' => true,
        ]);
        $conversation = $this->createConversation('Evolution link delivery');
        config()->set('attachments.temporary_links.organizations', (string) $conversation->organization_id);
        $resolver = $this->mock(StorageQuotaResolver::class);
        $resolver->shouldReceive('quotaBytes')->andReturn(1024 * 1024);
        $user = User::factory()->create([
            'organization_id' => $conversation->organization_id,
            'role' => User::ROLE_ADMIN,
        ]);
        $baseUrl = 'https://evolution.example.test/message/';
        $instanceKey = $conversation->whatsappInstance->instance_key;
        Http::preventStrayRequests();
        Http::fake([
            $baseUrl.'sendText/'.$instanceKey => Http::sequence()
                ->push(['key' => ['id' => 'xml-link']], 200)
                ->push(['key' => ['id' => 'json-link']], 200),
            $baseUrl.'sendMedia/'.$instanceKey => Http::response(['key' => ['id' => 'pdf-native']], 200),
        ]);

        $xml = '<NFe/>';
        $json = '{"documento":"teste"}';
        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachment' => UploadedFile::fake()->createWithContent('nota.xml', $xml),
        ])->assertOk()->assertJsonPath('success', true);

        $this->actingAs($user)->postJson(route('conversations.attachments.store', $conversation), [
            'attachments' => [
                UploadedFile::fake()->createWithContent('dados.json', $json),
                UploadedFile::fake()->create('documento.pdf', 1, 'application/pdf'),
            ],
        ])->assertOk()->assertJsonPath('success', true);

        $messages = $conversation->messages()->where('direction', 'outbound')->orderBy('id')->with('attachments')->get();
        $this->assertSame(['text', 'text', 'document'], $messages->pluck('message_type')->all());
        $this->assertSame(['xml-link', 'json-link', 'pdf-native'], $messages->pluck('external_message_id')->all());
        $links = app(TemporaryAttachmentLinkService::class);

        foreach ([$xml, $json] as $index => $bytes) {
            $message = $messages[$index];
            $attachment = $message->attachments->sole();
            $this->assertTrue($message->payload['temporary_attachment_link']);
            $this->assertMatchesRegularExpression('~https://example\\.test/d#[a-f0-9]{48}$~', $message->body);
            $token = substr($message->body, -48);
            $this->assertSame($attachment->id, $links->resolve($token)?->id);
            $this->assertSame($bytes, Storage::disk('r2')->get($attachment->storage_path));
        }

        $this->assertNull($messages[2]->attachments->sole()->temporary_link_digest);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request->url() === $baseUrl.'sendText/'.$instanceKey && str_contains($request['text'], 'https://example.test/d#'));
    }

    private function createConversation(string $name): Conversation
    {
        $organization = Organization::query()->create(['name' => $name, 'is_active' => true]);
        $department = Department::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Atendimento',
            'slug' => 'atendimento',
            'is_default' => true,
            'is_active' => true,
        ]);
        $instance = WhatsappInstance::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Principal',
            'provider' => 'evolution_go',
            'instance_key' => 'instance-'.$organization->id,
            'base_url' => 'https://evolution.example.test',
            'api_key' => 'test-key',
            'status' => 'connected',
            'is_active' => true,
        ]);
        $contact = Contact::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Contato',
            'phone' => '55119999'.str_pad((string) $organization->id, 5, '0', STR_PAD_LEFT),
        ]);

        return Conversation::query()->create([
            'organization_id' => $organization->id,
            'whatsapp_instance_id' => $instance->id,
            'contact_id' => $contact->id,
            'current_department_id' => $department->id,
            'status' => 'waiting',
            'priority' => 'normal',
            'origin' => 'whatsapp',
        ]);
    }

    private function inboundMedia(Conversation $conversation, ?string $binary, ?string $url = null): ConversationMessage
    {
        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'inbound',
            'sender_type' => 'contact',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => 'document',
            'media_url' => $url ?? 'data:application/pdf;base64,'.base64_encode((string) $binary),
            'media_mime_type' => 'application/pdf',
            'status' => 'received',
            'payload' => ['media_capture' => ['status' => 'pending', 'attempts' => 0]],
            'received_at' => now(),
        ]);
    }

    private function storedAttachment(Conversation $conversation, string $binary): ConversationAttachment
    {
        $message = $this->inboundMedia($conversation, $binary);
        $stored = app(ConversationAttachmentService::class)->storeBinaryAttachment(
            (int) $conversation->organization_id,
            $binary,
            'file.pdf',
        );

        return app(ConversationAttachmentService::class)->createAttachmentRecord($message, array_merge($stored, [
            'media_type' => 'document',
            'mime_type' => 'application/pdf',
            'display_name' => 'file.pdf',
            'original_name' => 'file.pdf',
        ]));
    }
}
