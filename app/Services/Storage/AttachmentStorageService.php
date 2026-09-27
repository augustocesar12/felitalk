<?php

namespace App\Services\Storage;

use App\Models\ConversationAttachment;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class AttachmentStorageService
{
    public function destinationDisk(): string
    {
        return (string) config('attachments.disk', 'local');
    }

    public function diskFor(ConversationAttachment|string $attachmentOrDisk)
    {
        $disk = $attachmentOrDisk instanceof ConversationAttachment
            ? (string) $attachmentOrDisk->storage_disk
            : $attachmentOrDisk;

        return Storage::disk($disk);
    }

    public function exists(ConversationAttachment|string $attachmentOrDisk, ?string $path = null): bool
    {
        $storagePath = $attachmentOrDisk instanceof ConversationAttachment
            ? (string) $attachmentOrDisk->storage_path
            : (string) $path;

        return $this->diskFor($attachmentOrDisk)->exists($storagePath);
    }

    public function get(ConversationAttachment $attachment): string
    {
        return $this->diskFor($attachment)->get($attachment->storage_path);
    }

    public function size(ConversationAttachment $attachment): int
    {
        return (int) $this->diskFor($attachment)->size($attachment->storage_path);
    }

    public function put(ConversationAttachment $attachment, string $contents): bool
    {
        return (bool) $this->diskFor($attachment)->put($attachment->storage_path, $contents);
    }

    public function temporaryUrl(ConversationAttachment $attachment, DateTimeInterface $expiresAt, array $options = []): string
    {
        return $this->diskFor($attachment)->temporaryUrl($attachment->storage_path, $expiresAt, $options);
    }

    public function usesPresignedDelivery(ConversationAttachment $attachment): bool
    {
        return $attachment->storage_disk === 'r2';
    }

    /** @return array{storage_disk:string,storage_path:string,stored_name:string} */
    public function storeUploaded(UploadedFile $file, string $organizationStorageUuid): array
    {
        return $this->storeStream(
            $file->getRealPath(),
            $file->getClientOriginalName(),
            $file->extension() ?: 'bin',
            $organizationStorageUuid
        );
    }

    /** @return array{storage_disk:string,storage_path:string,stored_name:string} */
    public function storeBinary(string $binary, string $originalName, string $organizationStorageUuid): array
    {
        $extension = pathinfo($originalName, PATHINFO_EXTENSION) ?: 'bin';
        $storedName = (string) Str::uuid().'.'.strtolower($extension);
        $path = $this->key($organizationStorageUuid, $storedName);
        $diskName = $this->destinationDisk();
        if (! $this->diskFor($diskName)->put($path, $binary)) {
            throw new RuntimeException('Attachment storage write failed.');
        }

        return ['storage_disk' => $diskName, 'storage_path' => $path, 'stored_name' => $storedName];
    }

    public function delete(string $disk, string $path): bool
    {
        return $this->diskFor($disk)->delete($path);
    }

    public function deleteObjectIdempotently(string $disk, string $path): void
    {
        if (! $this->exists($disk, $path)) {
            return;
        }

        if (! $this->delete($disk, $path) || $this->exists($disk, $path)) {
            throw new RuntimeException('Attachment storage deletion was not confirmed.');
        }
    }

    public function deleteDirectory(string $disk, string $path): void
    {
        $filesystem = $this->diskFor($disk);
        if (! $filesystem->directoryExists($path)) {
            return;
        }

        if (! $filesystem->deleteDirectory($path) || $filesystem->directoryExists($path)) {
            throw new RuntimeException('Attachment storage prefix deletion was not confirmed.');
        }
    }

    public function key(string $organizationStorageUuid, string $storedName): string
    {
        return sprintf('organizations/%s/attachments/%s/%s', $organizationStorageUuid, now()->format('Y/m'), $storedName);
    }

    private function storeStream(string|false $sourcePath, string $originalName, string $extension, string $organizationStorageUuid): array
    {
        if (! is_string($sourcePath) || ! is_file($sourcePath)) {
            throw new RuntimeException('Uploaded attachment temporary file is unavailable.');
        }

        $storedName = (string) Str::uuid().'.'.strtolower($extension);
        $path = $this->key($organizationStorageUuid, $storedName);
        $diskName = $this->destinationDisk();
        $stream = fopen($sourcePath, 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException('Uploaded attachment could not be opened.');
        }

        try {
            if (! $this->diskFor($diskName)->writeStream($path, $stream)) {
                throw new RuntimeException('Attachment storage write failed.');
            }
        } finally {
            fclose($stream);
        }

        return ['storage_disk' => $diskName, 'storage_path' => $path, 'stored_name' => $storedName];
    }
}
