<?php

namespace Tests\Feature;

use App\Contracts\StorageQuotaResolver;
use App\Models\ConversationAttachment;
use App\Models\Organization;
use App\Services\Storage\AttachmentStorageService;
use App\Services\Storage\StorageQuotaService;
use App\Services\WhatsApp\ConversationAttachmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StorageQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservations_prevent_two_uploads_from_exceeding_remaining_quota(): void
    {
        $organization = Organization::query()->create(['name' => 'Quota test']);
        $this->bindQuota(100);
        $quota = app(StorageQuotaService::class);

        $quota->reserve((int) $organization->id, 80);

        try {
            $quota->reserve((int) $organization->id, 80);
            $this->fail('A concurrent-sized reservation should exceed the quota.');
        } catch (ValidationException) {
            $this->assertSame(80, $quota->snapshot((int) $organization->id)['reserved_bytes']);
        }
    }

    public function test_quota_allows_exact_limit_and_blocks_the_next_byte(): void
    {
        $organization = Organization::query()->create(['name' => 'Quota exact']);
        $this->bindQuota(100);
        $quota = app(StorageQuotaService::class);
        $quota->reserve((int) $organization->id, 100);

        $this->assertSame(0, $quota->snapshot((int) $organization->id)['available_bytes']);
        $this->expectException(ValidationException::class);
        $quota->reserve((int) $organization->id, 1);
    }

    public function test_commit_release_and_reconcile_keep_accounting_in_bytes(): void
    {
        $organization = Organization::query()->create(['name' => 'Quota ledger']);
        $this->bindQuota(100);
        $quota = app(StorageQuotaService::class);
        $quota->reserve((int) $organization->id, 40);
        $quota->commit((int) $organization->id, 25);
        $quota->release((int) $organization->id, 15);

        $this->assertSame(25, $quota->snapshot((int) $organization->id)['used_bytes']);
        $this->assertSame(0, $quota->snapshot((int) $organization->id)['reserved_bytes']);

        $result = $quota->reconcile((int) $organization->id, 32);
        $this->assertSame(['previous_bytes' => 25, 'calculated_bytes' => 32], $result);
        $this->assertSame(32, $quota->snapshot((int) $organization->id)['used_bytes']);
    }

    public function test_quota_status_uses_exact_integer_percentage_thresholds(): void
    {
        $organization = Organization::query()->create(['name' => 'Quota thresholds']);
        $this->bindQuota(100);
        $quota = app(StorageQuotaService::class);
        $quota->reconcile((int) $organization->id, 80);
        $snapshot = $quota->snapshot((int) $organization->id);
        $this->assertSame(80, $snapshot['percent']);
        $this->assertSame('warning', $snapshot['status']);

        $quota->reconcile((int) $organization->id, 90);
        $this->assertSame('strong_warning', $quota->snapshot((int) $organization->id)['status']);
    }

    public function test_storage_keys_use_opaque_uuids_and_can_read_both_disks(): void
    {
        Storage::fake('local');
        Storage::fake('r2');
        config()->set('attachments.disk', 'r2');
        $storage = app(AttachmentStorageService::class);
        $stored = $storage->storeBinary('private bytes', 'Maria Silva 5511999999999.pdf', '0b2d8155-cf93-4c0d-94a6-174fd0fd0027');

        $this->assertSame('r2', $stored['storage_disk']);
        $this->assertStringNotContainsString('Maria', $stored['storage_path']);
        $this->assertStringNotContainsString('5511999999999', $stored['storage_path']);
        $this->assertStringContainsString('0b2d8155-cf93-4c0d-94a6-174fd0fd0027', $stored['storage_path']);

        $uploaded = $storage->storeUploaded(
            UploadedFile::fake()->create('Contato 5511999999999.pdf', 1, 'application/pdf'),
            '0b2d8155-cf93-4c0d-94a6-174fd0fd0027'
        );
        Storage::disk('r2')->assertExists($uploaded['storage_path']);
        $this->assertStringNotContainsString('Contato', $uploaded['storage_path']);

        $localAttachment = new ConversationAttachment([
            'storage_disk' => 'local', 'storage_path' => 'legacy/old.pdf',
        ]);
        Storage::disk('local')->put('legacy/old.pdf', 'legacy');
        $this->assertSame('legacy', $storage->get($localAttachment));

        $r2Attachment = new ConversationAttachment($stored);
        $this->assertSame('private bytes', $storage->get($r2Attachment));
    }

    public function test_storage_reconcile_command_accepts_one_organization(): void
    {
        $organization = Organization::query()->create(['name' => 'Reconcile command']);
        $this->bindQuota(100);
        $quota = app(StorageQuotaService::class);
        $quota->reserve((int) $organization->id, 40);
        $quota->commit((int) $organization->id, 40);

        $this->assertSame(0, Artisan::call('storage:reconcile', ['--organization' => $organization->id]));
        $this->assertSame(0, $quota->snapshot((int) $organization->id)['used_bytes']);
    }

    public function test_r2_smoke_command_cleans_up_its_random_probe_object(): void
    {
        Storage::fake('r2');
        config()->set('filesystems.disks.r2.key', 'test-key');
        config()->set('filesystems.disks.r2.secret', 'test-secret');
        config()->set('filesystems.disks.r2.bucket', 'test-bucket');
        config()->set('filesystems.disks.r2.endpoint', 'https://r2.example.test');

        $this->assertSame(0, Artisan::call('storage:r2-smoke'));
        $this->assertSame([], Storage::disk('r2')->allFiles('_smoke'));
    }

    public function test_failed_storage_write_releases_quota_reservation(): void
    {
        $organization = Organization::query()->create(['name' => 'Storage failure']);
        $this->bindQuota(100);
        $storage = \Mockery::mock(AttachmentStorageService::class);
        $storage->shouldReceive('storeBinary')->once()->andThrow(new \RuntimeException('write failed'));
        app()->instance(AttachmentStorageService::class, $storage);

        try {
            app(ConversationAttachmentService::class)
                ->storeBinaryAttachment((int) $organization->id, 'bytes', 'file.pdf');
            $this->fail('The simulated storage failure should bubble up.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('write failed', $exception->getMessage());
        }

        $this->assertSame(0, app(StorageQuotaService::class)->snapshot((int) $organization->id)['reserved_bytes']);
    }

    private function bindQuota(int $bytes): void
    {
        config()->set('storage_quota.enabled', true);
        app()->bind(StorageQuotaResolver::class, fn () => new class($bytes) implements StorageQuotaResolver
        {
            public function __construct(private readonly int $bytes) {}

            public function quotaBytes(Organization $organization): int
            {
                return $this->bytes;
            }
        });
    }
}
