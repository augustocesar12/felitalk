<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Exceptions\StorageQuotaExceededException;
use App\Jobs\CaptureInboundConversationAttachment;
use App\Jobs\DeleteAttachmentObject;
use App\Jobs\RetryGeneratedConversationAttachment;
use App\Models\AttachmentDeletionOutbox;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\ConversationMessage;
use App\Models\ConversationPayment;
use App\Models\Department;
use App\Models\Organization;
use App\Models\OrganizationStorageUsage;
use App\Models\WhatsappInstance;
use App\Services\Payments\PaymentFlowService;
use App\Services\Storage\AttachmentDeletionService;
use App\Services\Storage\AttachmentStorageService;
use App\Services\Storage\StorageQuotaService;
use App\Services\Storage\TemporaryAttachmentLinkService;
use App\Services\WhatsApp\ConversationAttachmentService;
use App\Services\WhatsApp\EvolutionGoService;
use App\Services\WhatsApp\FiscalDocumentPolicy;
use App\Tenancy\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class AttachmentStorageHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_attachment_recovery_commands_are_scheduled_without_overlap(): void
    {
        $events = collect(app(Schedule::class)->events());

        $deletions = $events->first(fn ($event) => str_contains($event->command ?? '', 'attachments:retry-deletions --limit=100'));
        $pending = $events->first(fn ($event) => str_contains($event->command ?? '', 'attachments:retry-pending --limit=100'));

        $this->assertNotNull($deletions);
        $this->assertSame('*/15 * * * *', $deletions->expression);
        $this->assertTrue($deletions->withoutOverlapping);
        $this->assertNotNull($pending);
        $this->assertSame('0 * * * *', $pending->expression);
        $this->assertTrue($pending->withoutOverlapping);
    }

    public function test_inbound_quota_block_is_auditable_and_retry_is_idempotent(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('Inbound quota');
        $message = $this->inboundMedia($conversation, 'quota-bytes');
        $this->bindQuota(0);

        try {
            app(ConversationAttachmentService::class)->captureInboundAttachment($message);
            $this->fail('Quota exhaustion should block the inbound capture.');
        } catch (StorageQuotaExceededException) {
            // Expected: the message remains as an auditable capture backlog item.
        }

        $message->refresh();
        $this->assertSame('quota_blocked', $message->mediaCaptureStatus());
        $this->assertSame('received', $message->status);
        $this->assertSame(0, $message->attachments()->count());
        $this->assertDatabaseHas('conversation_messages', ['id' => $message->id]);

        $this->bindQuota(100);
        $attachment = app(ConversationAttachmentService::class)->captureInboundAttachment($message);
        $duplicate = app(ConversationAttachmentService::class)->captureInboundAttachment($message->fresh());

        $this->assertSame($attachment?->id, $duplicate?->id);
        $this->assertSame(1, $message->attachments()->count());
        $this->assertSame('captured', $message->fresh()->mediaCaptureStatus());
    }

    public function test_provider_failure_is_distinct_from_quota_and_preserves_inbound_message(): void
    {
        Storage::fake('local');
        Http::fake(['*' => Http::response('provider unavailable', 503)]);
        $conversation = $this->createConversation('Inbound provider');
        $message = $this->inboundMedia($conversation, null, 'https://provider.example.test/media/1');
        $this->bindQuota(1000);

        try {
            app(ConversationAttachmentService::class)->captureInboundAttachment($message);
            $this->fail('Provider failure should bubble for the bounded job retry.');
        } catch (RuntimeException) {
            $this->assertSame('provider_failed', $message->fresh()->mediaCaptureStatus());
        }

        $this->assertDatabaseHas('conversation_messages', ['id' => $message->id]);
        $this->assertSame(0, $message->attachments()->count());
    }

    public function test_inbound_capture_job_stops_automatic_retry_when_quota_is_blocked(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation('Inbound bounded retry');
        $message = $this->inboundMedia($conversation, 'quota-blocked');
        $this->bindQuota(0);

        (new CaptureInboundConversationAttachment(
            (int) $message->id,
            (int) $conversation->organization_id,
        ))->handle(app(ConversationAttachmentService::class), app(TenantContext::class));

        $this->assertSame('quota_blocked', $message->fresh()->mediaCaptureStatus());
        $this->assertSame(0, $message->attachments()->count());
    }

    public function test_generated_qr_quota_failure_is_explicit_and_retry_does_not_duplicate(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation('Generated QR');
        Storage::disk('local')->put('payments/qr.png', 'qr-bytes');
        $payment = $this->payment($conversation, [
            'qr_code_storage_disk' => 'local',
            'qr_code_storage_path' => 'payments/qr.png',
        ]);
        $message = $this->generatedMessage($conversation, $payment, 'payment_qr', 'image', 'image/png');
        $this->bindQuota(0);

        app(PaymentFlowService::class)->retryGeneratedAttachment($message);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('quota_blocked', $message->internalMediaStatus());
        $this->assertSame(0, $message->attachments()->count());
        $this->assertNull($message->external_message_id);

        $this->bindQuota(1000);
        $provider = \Mockery::mock(EvolutionGoService::class);
        $provider->shouldReceive('sendAttachment')->once()->andReturn([
            'ok' => true,
            'external_message_id' => 'generated-qr-1',
        ]);
        app()->instance(EvolutionGoService::class, $provider);
        app()->forgetInstance(PaymentFlowService::class);

        app(PaymentFlowService::class)->retryGeneratedAttachment($message->fresh());
        app(PaymentFlowService::class)->retryGeneratedAttachment($message->fresh());

        $message->refresh();
        $this->assertSame('sent', $message->status);
        $this->assertSame('sent', $message->internalMediaStatus());
        $this->assertSame('generated-qr-1', $message->external_message_id);
        $this->assertSame(1, $message->attachments()->count());
    }

    public function test_generated_receipt_quota_failure_has_terminal_recoverable_state(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation('Generated receipt');
        $payment = $this->payment($conversation, ['status' => 'paid', 'paid_at' => now()]);
        $message = $this->generatedMessage($conversation, $payment, 'payment_receipt', 'document', 'application/pdf');
        $this->bindQuota(0);

        app(PaymentFlowService::class)->retryGeneratedAttachment($message);

        $message->refresh();
        $this->assertSame('failed', $message->status);
        $this->assertSame('quota_blocked', $message->internalMediaStatus());
        $this->assertSame('storage_quota_exceeded', $message->payload['internal_media']['last_error_code']);
        $this->assertSame(0, $message->attachments()->count());
    }

    public function test_retry_pending_command_is_tenant_scoped_and_queues_both_recoverable_types(): void
    {
        Queue::fake();
        $first = $this->createConversation('Retry tenant A');
        $second = $this->createConversation('Retry tenant B');
        $inbound = $this->inboundMedia($first, 'pending');
        $inbound->forceFill(['payload' => ['media_capture' => ['status' => 'quota_blocked']]])->save();
        $payment = $this->payment($first);
        $generated = $this->generatedMessage($first, $payment, 'payment_receipt', 'document', 'application/pdf');
        $other = $this->inboundMedia($second, 'other');
        $other->forceFill(['payload' => ['media_capture' => ['status' => 'quota_blocked']]])->save();

        $this->assertSame(0, Artisan::call('attachments:retry-pending', [
            '--organization_id' => $first->organization_id,
        ]));

        Queue::assertPushed(CaptureInboundConversationAttachment::class, 1);
        Queue::assertPushed(CaptureInboundConversationAttachment::class, fn ($job) => $job->messageId === $inbound->id);
        Queue::assertPushed(RetryGeneratedConversationAttachment::class, 1);
        Queue::assertPushed(RetryGeneratedConversationAttachment::class, fn ($job) => $job->messageId === $generated->id);
        Queue::assertNotPushed(CaptureInboundConversationAttachment::class, fn ($job) => $job->messageId === $other->id);
    }

    public function test_attachment_delete_releases_quota_only_after_local_object_is_deleted(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('Local deletion');
        $this->bindQuota(1000);
        $attachment = $this->storedAttachment($conversation, 'local-bytes');
        $path = $attachment->storage_path;

        $attachment->delete();
        $outbox = AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->firstOrFail();

        Storage::disk('local')->assertExists($path);
        $this->assertSame(strlen('local-bytes'), $this->usage($conversation)->used_bytes);
        $this->assertSame(strlen('local-bytes'), app(StorageQuotaService::class)->pendingDeletionBytes((int) $conversation->organization_id));

        app(AttachmentDeletionService::class)->process((int) $outbox->id);
        app(AttachmentDeletionService::class)->process((int) $outbox->id);

        Storage::disk('local')->assertMissing($path);
        $this->assertSame('deleted', $outbox->fresh()->status);
        $this->assertSame(0, $this->usage($conversation)->used_bytes);
    }

    public function test_staged_delete_does_not_remove_object_while_source_record_still_exists(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('Delete rollback guard');
        $this->bindQuota(1000);
        $attachment = $this->storedAttachment($conversation, 'still-referenced');
        $path = $attachment->storage_path;
        $outbox = app(AttachmentDeletionService::class)->stageAttachment($attachment, 'test_guard');

        app(AttachmentDeletionService::class)->process((int) $outbox->id);

        Storage::disk('local')->assertExists($path);
        $this->assertSame('pending', $outbox->fresh()->status);
        $this->assertSame(0, app(StorageQuotaService::class)->pendingDeletionBytes((int) $conversation->organization_id));
        $this->assertSame(strlen('still-referenced'), $this->usage($conversation)->used_bytes);
    }

    public function test_failed_object_delete_stays_pending_and_keeps_quota_until_retry(): void
    {
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        Queue::fake();
        $conversation = $this->createConversation('R2 deletion retry');
        $this->bindQuota(1000);
        $attachment = $this->storedAttachment($conversation, 'r2-bytes');
        $path = $attachment->storage_path;
        $attachment->delete();
        $outbox = AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->firstOrFail();

        $storage = \Mockery::mock(AttachmentStorageService::class);
        $storage->shouldReceive('deleteObjectIdempotently')->once()->andThrow(new RuntimeException('delete failed'));
        $service = new AttachmentDeletionService($storage, app(StorageQuotaService::class));
        try {
            $service->process((int) $outbox->id);
            $this->fail('Delete failure should be retried.');
        } catch (RuntimeException) {
            $this->assertSame('failed', $outbox->fresh()->status);
        }

        Storage::disk('r2')->assertExists($path);
        $this->assertSame(strlen('r2-bytes'), $this->usage($conversation)->used_bytes);

        app(AttachmentDeletionService::class)->process((int) $outbox->id);
        Storage::disk('r2')->assertMissing($path);
        $this->assertSame(0, $this->usage($conversation)->used_bytes);
    }

    public function test_message_and_conversation_cascades_stage_only_their_tenant_objects(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->bindQuota(1000);
        $first = $this->createConversation('Cascade A');
        $second = $this->createConversation('Cascade B');
        $firstAttachment = $this->storedAttachment($first, 'first');
        $secondAttachment = $this->storedAttachment($second, 'second');

        $firstAttachment->message->delete();

        $this->assertDatabaseMissing('conversation_attachments', ['id' => $firstAttachment->id]);
        $this->assertDatabaseHas('conversation_attachments', ['id' => $secondAttachment->id]);
        $this->assertSame(1, AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->count());
        $this->assertSame((int) $first->organization_id, (int) AttachmentDeletionOutbox::query()->firstOrFail()->organization_id);

        $second->forceDelete();
        $this->assertDatabaseMissing('conversation_attachments', ['id' => $secondAttachment->id]);
        $this->assertSame(2, AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->count());
    }

    public function test_organization_delete_preserves_object_and_prefix_tombstones(): void
    {
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        Queue::fake();
        $this->bindQuota(1000);
        $conversation = $this->createConversation('Organization cascade');
        $attachment = $this->storedAttachment($conversation, 'tenant-object');
        $organizationId = (int) $conversation->organization_id;
        $storageUuid = $this->usage($conversation)->storage_uuid;

        $conversation->organization->delete();

        $this->assertDatabaseMissing('conversation_attachments', ['id' => $attachment->id]);
        $this->assertDatabaseHas('attachment_deletion_outbox', [
            'organization_id' => $organizationId,
            'organization_storage_uuid' => $storageUuid,
            'object_type' => 'attachment',
        ]);
        $this->assertDatabaseHas('attachment_deletion_outbox', [
            'organization_id' => $organizationId,
            'organization_storage_uuid' => $storageUuid,
            'object_type' => 'organization_prefix',
            'storage_path' => 'organizations/'.$storageUuid,
        ]);
    }

    public function test_reconcile_counts_pending_deletions_until_physical_delete_succeeds(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('Reconcile deletion');
        $this->bindQuota(1000);
        $attachment = $this->storedAttachment($conversation, 'pending-delete');
        $bytes = $attachment->file_size;
        $attachment->delete();

        Artisan::call('storage:reconcile', ['--organization' => $conversation->organization_id]);
        $this->assertSame($bytes, $this->usage($conversation)->used_bytes);

        $outbox = AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->firstOrFail();
        app(AttachmentDeletionService::class)->process((int) $outbox->id);
        Artisan::call('storage:reconcile', ['--organization' => $conversation->organization_id]);
        $this->assertSame(0, $this->usage($conversation)->used_bytes);
    }

    public function test_retry_deletions_command_only_queues_due_outbox_records(): void
    {
        Queue::fake();
        $conversation = $this->createConversation('Deletion command');
        $this->bindQuota(1000);
        $attachment = $this->storedAttachment($conversation, 'delete-command');
        $attachment->delete();
        $outbox = AttachmentDeletionOutbox::query()->where('object_type', 'attachment')->firstOrFail();

        Queue::fake();
        $this->assertSame(0, Artisan::call('attachments:retry-deletions'));
        Queue::assertPushed(DeleteAttachmentObject::class, fn ($job) => $job->outboxId === $outbox->id);
    }

    public function test_xml_upload_is_stored_as_document_with_original_bytes_and_name(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation('XML upload');
        $this->bindQuota(10000);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe"><NFe/></nfeProc>';
        $file = UploadedFile::fake()->createWithContent('nota-sintetica.xml', $xml);
        $service = app(ConversationAttachmentService::class);
        $service->validateUploadedAttachment($file, 'attachment', $conversation->whatsappInstance);
        $message = $this->inboundMedia($conversation, $xml);
        $attributes = $service->storeUploadedAttachment($conversation, $message, $file);
        $attachment = $service->createAttachmentRecord($message, $attributes);

        $this->assertSame('document', $attachment->media_type);
        $this->assertSame('application/xml', $attachment->mime_type);
        $this->assertSame('nota-sintetica.xml', $attachment->original_name);
        $this->assertSame('nota-sintetica.xml', $attachment->display_name);
        $this->assertSame($xml, Storage::disk('local')->get($attachment->storage_path));
        $this->assertSame(strlen($xml), $this->usage($conversation)->used_bytes);
    }

    public function test_new_document_validation_rejects_unsupported_provider_and_invalid_files(): void
    {
        $service = app(ConversationAttachmentService::class);
        $meta = new WhatsappInstance(['provider' => 'whatsapp_cloud_api']);
        $evolution = new WhatsappInstance(['provider' => 'evolution_go']);
        $this->assertStringContainsString('.xml', $service->inputAcceptAttribute($evolution));
        $this->assertStringNotContainsString('.xml', $service->inputAcceptAttribute($meta));
        $this->assertStringContainsString('.txt', $service->inputAcceptAttribute($meta));
        $service->validateUploadedAttachment(UploadedFile::fake()->createWithContent('relatorio.txt', "Registro sintetico\nTotal: 42\n"), 'attachment', $meta);

        $cases = [
            ['nota.xml', '<NFe/>', $meta],
            ['nota.xml', '<NFe>', $evolution],
            ['nota.xml', '<!DOCTYPE NFe><NFe/>', $evolution],
            ['nota.xml', 'nao e XML', $evolution],
            ['certificado.pfx', 'fixture sintetica sem certificado', $evolution],
            ['certificado.p12', 'fixture sintetica sem certificado', $evolution],
            ['relatorio.txt', "Texto\0binario", $meta],
            ['relatorio.txt', '-----BEGIN PRIVATE KEY----- fixture -----END PRIVATE KEY-----', $meta],
        ];
        foreach ($cases as [$name, $bytes, $instance]) {
            try {
                $service->validateUploadedAttachment(UploadedFile::fake()->createWithContent($name, $bytes), 'attachments.0', $instance);
                $this->fail('Documento deveria ser rejeitado: '.$name);
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('attachments.0', $exception->errors());
            }
        }
    }

    public function test_inbound_xml_is_captured_once_and_invalid_xml_is_not_stored(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('XML inbound');
        $this->bindQuota(10000);
        $service = app(ConversationAttachmentService::class);
        $xml = '<?xml version="1.0"?><NFe/>';
        $message = $this->inboundMedia($conversation, null, 'data:application/xml;base64,'.base64_encode($xml));
        $message->update(['media_mime_type' => 'application/xml', 'payload' => [
            'data' => ['message' => ['documentMessage' => ['fileName' => 'recebido.xml', 'mimetype' => 'application/xml']]],
        ]]);

        $attachment = $service->captureInboundAttachment($message);
        $this->assertNotNull($attachment);
        $this->assertSame('recebido.xml', $attachment->display_name);
        $this->assertSame('application/xml', $attachment->mime_type);
        $this->assertSame($xml, Storage::disk('local')->get($attachment->storage_path));
        $this->assertSame($attachment->id, $service->captureInboundAttachment($message->fresh())?->id);

        $bad = $this->inboundMedia($conversation, null, 'data:application/xml;base64,'.base64_encode('<NFe>'));
        $bad->update(['media_mime_type' => 'application/xml']);
        $this->assertNull($service->captureInboundAttachment($bad));
        $this->assertSame('rejected_document', $bad->fresh()->mediaCaptureStatus());
        $this->assertSame('received', $bad->fresh()->status);
        $this->assertSame(0, $bad->attachments()->count());
        $this->assertNull($service->captureInboundAttachment($bad->fresh()));
        $this->assertSame(strlen($xml), $this->usage($conversation)->used_bytes);
    }

    public function test_meta_inbound_filename_is_preserved_in_document_metadata(): void
    {
        $conversation = $this->createConversation('Meta filename');
        $message = $this->inboundMedia($conversation, 'synthetic');
        $message->update(['payload' => ['entry' => [['changes' => [['value' => ['messages' => [[
            'document' => ['id' => 'synthetic-media-id', 'filename' => 'relatorio.txt', 'mime_type' => 'text/plain'],
        ]]]]]]]]]);
        $metadata = app(ConversationAttachmentService::class)->extractInboundMetadata($message);

        $this->assertSame('relatorio.txt', $metadata['original_name']);
        $this->assertSame('text/plain', $metadata['mime_type']);
    }

    public function test_csv_upload_preserves_text_and_is_provider_scoped(): void
    {
        Storage::fake('local');
        $conversation = $this->createConversation('CSV upload');
        $this->bindQuota(10000);
        $bytes = "codigo;descricao;valor\n1;Registro sintetico;42,00\n";
        $file = UploadedFile::fake()->createWithContent('relatorio.csv', $bytes);
        $service = app(ConversationAttachmentService::class);
        $message = $this->inboundMedia($conversation, $bytes);
        $attributes = $service->storeUploadedAttachment($conversation, $message, $file);
        $attachment = $service->createAttachmentRecord($message, $attributes);
        $this->assertSame('text/csv', $attachment->mime_type);
        $this->assertSame('relatorio.csv', $attachment->display_name);
        $this->assertSame($bytes, Storage::disk('local')->get($attachment->storage_path));
        $this->assertTrue(FiscalDocumentPolicy::requiresDownload($attachment->mime_type, $attachment->display_name));

        try {
            $service->validateUploadedAttachment($file, 'attachment', new WhatsappInstance(['provider' => 'whatsapp_cloud_api']));
            $this->fail('CSV is not listed as a supported Cloud API format.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Cloud API', $exception->errors()['attachment'][0]);
        }
    }

    public function test_zip_metadata_policy_accepts_documents_and_rejects_restricted_members(): void
    {
        $this->assertTrue(FiscalDocumentPolicy::available('zip'));
        $zip = $this->syntheticZip('relatorios/dados.csv');
        $this->assertTrue(FiscalDocumentPolicy::valid('zip', $zip));
        $this->assertFalse(FiscalDocumentPolicy::valid('zip', 'not a zip'));
        foreach (['../dados.csv', '/dados.csv', 'chave.pfx', 'chave.p12', 'programa.exe', 'aninhado.zip'] as $name) {
            $this->assertFalse(FiscalDocumentPolicy::valid('zip', $this->syntheticZip($name)), $name);
        }
        $service = app(ConversationAttachmentService::class);
        $service->validateUploadedAttachment(UploadedFile::fake()->createWithContent('documentos.zip', $zip), 'attachment', new WhatsappInstance(['provider' => 'evolution_go']));
    }

    public function test_cer_requires_a_single_public_x509_certificate(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'synthetic-attachment-test.invalid'], $key);
        $this->assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        $this->assertNotFalse($cert);
        $this->assertTrue(openssl_x509_export($cert, $pem));
        $this->assertTrue(openssl_pkey_export($key, $private));
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        $this->assertIsString($der);
        $this->assertTrue(FiscalDocumentPolicy::valid('cer', $pem));
        $this->assertTrue(FiscalDocumentPolicy::valid('cer', $der));
        $this->assertFalse(FiscalDocumentPolicy::valid('cer', $private));
        $this->assertFalse(FiscalDocumentPolicy::valid('cer', $pem.$private));
        $this->assertFalse(FiscalDocumentPolicy::valid('cer', $der.'trailing bytes'));
        app(ConversationAttachmentService::class)->validateUploadedAttachment(
            UploadedFile::fake()->createWithContent('publico.cer', $der), 'attachment', new WhatsappInstance(['provider' => 'evolution_go']),
        );
    }

    public function test_rar_fails_closed_without_inspector_and_malformed_archives_are_rejected(): void
    {
        $service = app(ConversationAttachmentService::class);
        $evolution = new WhatsappInstance(['provider' => 'evolution_go']);
        $meta = new WhatsappInstance(['provider' => 'whatsapp_cloud_api']);
        $this->assertStringNotContainsString('.rar', $service->inputAcceptAttribute($meta));
        $this->assertFalse(FiscalDocumentPolicy::valid('rar', "Rar!\x1a\x07\x00invalid"));
        if (! FiscalDocumentPolicy::available('rar')) {
            $this->assertStringNotContainsString('.rar', $service->inputAcceptAttribute($evolution));
            try {
                $service->validateUploadedAttachment(UploadedFile::fake()->createWithContent('documentos.rar', 'synthetic'), 'attachment', $evolution);
                $this->fail('RAR must not be accepted without an inspector.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('indisponivel', $exception->errors()['attachment'][0]);
            }
        }
    }

    public function test_inbound_zip_is_retained_and_restricted_archive_is_rejected(): void
    {
        Storage::fake('local');
        Queue::fake();
        $conversation = $this->createConversation('ZIP inbound');
        $this->bindQuota(10000);
        $service = app(ConversationAttachmentService::class);
        foreach ([['dados.csv', true], ['certificado.p12', false]] as [$entry, $accepted]) {
            $bytes = $this->syntheticZip($entry);
            $message = $this->inboundMedia($conversation, null, 'data:application/zip;base64,'.base64_encode($bytes));
            $message->update(['media_mime_type' => 'application/zip', 'payload' => [
                'data' => ['message' => ['documentMessage' => ['fileName' => 'documentos.zip', 'mimetype' => 'application/zip']]],
            ]]);
            $attachment = $service->captureInboundAttachment($message);
            if ($accepted) {
                $this->assertNotNull($attachment);
                $this->assertSame('application/zip', $attachment->mime_type);
                $this->assertSame($bytes, Storage::disk('local')->get($attachment->storage_path));
            } else {
                $this->assertNull($attachment);
                $this->assertSame('rejected_document', $message->fresh()->mediaCaptureStatus());
                $this->assertSame(0, $message->attachments()->count());
            }
        }
    }

    private function syntheticZip(string $name): string
    {
        $path = tempnam(sys_get_temp_dir(), 'felitalk-test-zip-');
        $this->assertIsString($path);
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::OVERWRITE));
            $this->assertTrue($zip->addFromString($name, 'conteudo sintetico'));
            $this->assertTrue($zip->close());
            $bytes = file_get_contents($path);
            $this->assertIsString($bytes);

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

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
            } catch (ValidationException) {
                $this->assertTrue(true);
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
        $this->bindQuota(1024 * 1024);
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

    private function payment(Conversation $conversation, array $attributes = []): ConversationPayment
    {
        return ConversationPayment::query()->create(array_merge([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'contact_id' => $conversation->contact_id,
            'provider' => 'abacatepay',
            'status' => 'pending',
            'amount' => 1000,
            'currency' => 'BRL',
            'quantity' => 1,
            'provider_payment_id' => 'payment-'.$conversation->organization_id,
        ], $attributes));
    }

    private function generatedMessage(
        Conversation $conversation,
        ConversationPayment $payment,
        string $source,
        string $type,
        string $mime,
    ): ConversationMessage {
        return ConversationMessage::query()->create([
            'organization_id' => $conversation->organization_id,
            'conversation_id' => $conversation->id,
            'department_id' => $conversation->current_department_id,
            'whatsapp_instance_id' => $conversation->whatsapp_instance_id,
            'direction' => 'outbound',
            'sender_type' => 'system',
            'contact_phone' => $conversation->contact->phone,
            'message_type' => $type,
            'media_mime_type' => $mime,
            'status' => 'failed',
            'payload' => [
                'source' => $source,
                'payment_id' => $payment->id,
                'internal_media' => [
                    'status' => 'quota_blocked',
                    'source' => $source,
                    'payment_id' => $payment->id,
                    'attempts' => 0,
                ],
            ],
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

    private function usage(Conversation $conversation): OrganizationStorageUsage
    {
        return OrganizationStorageUsage::query()->where('organization_id', $conversation->organization_id)->firstOrFail();
    }

    private function bindQuota(int $bytes): void
    {
        config()->set('storage_quota.enabled', true);
        app()->bind(StorageQuotaResolver::class, fn () => new class($bytes) implements StorageQuotaResolver {
            public function __construct(private readonly int $bytes) {}

            public function quotaBytes(Organization $organization): int
            {
                return $this->bytes;
            }
        });
    }
}
