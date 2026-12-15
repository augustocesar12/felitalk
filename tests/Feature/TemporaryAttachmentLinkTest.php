<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\Department;
use App\Models\Organization;
use App\Models\WhatsappInstance;
use App\Services\Storage\TemporaryAttachmentLinkService;
use App\Services\WhatsApp\ConversationAttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
