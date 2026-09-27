<?php

namespace App\Console\Commands;

use App\Services\Storage\AttachmentStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class StorageR2SmokeCommand extends Command
{
    protected $signature = 'storage:r2-smoke';

    protected $description = 'Safely verify private R2 write, read, and delete access.';

    public function handle(AttachmentStorageService $storage): int
    {
        foreach (['key', 'secret', 'bucket', 'endpoint'] as $setting) {
            if (blank(config('filesystems.disks.r2.'.$setting))) {
                $this->error('R2 configuration is incomplete; no credential values were printed.');

                return self::FAILURE;
            }
        }

        $path = '_smoke/'.Str::uuid().'.txt';
        $marker = 'felitalk-r2-smoke:'.Str::uuid();
        $disk = $storage->diskFor('r2');
        $deleted = false;
        $stage = 'write';

        try {
            if (! $disk->put($path, $marker) || ! $disk->exists($path)) {
                throw new RuntimeException('R2 write or exists check failed.');
            }
            $stage = 'read';
            if ($disk->get($path) !== $marker) {
                throw new RuntimeException('R2 read-back check failed.');
            }
            $stage = 'delete';
            if (! $disk->delete($path) || $disk->exists($path)) {
                throw new RuntimeException('R2 cleanup check failed.');
            }
            $deleted = true;
            $this->info('R2 private write/read/delete smoke check passed.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('R2 smoke check failed.', ['stage' => $stage, 'exception' => $exception::class]);
            $this->error('R2 smoke check failed. Exception details and credentials were not printed.');

            return self::FAILURE;
        } finally {
            if (! $deleted) {
                try {
                    if ($disk->exists($path)) {
                        $disk->delete($path);
                    }
                } catch (Throwable $cleanupException) {
                    Log::error('R2 smoke object cleanup failed.', ['exception' => $cleanupException::class]);
                }
            }
        }
    }
}
