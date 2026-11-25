<?php

namespace App\Domain\Shared\Attachments;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\Support\TenantStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AttachmentService
{
    public const MAX_KB = 10240; // 10 MB

    public const ALLOWED_MIMES = [
        'application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic',
        'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public function __construct(private TenantStorage $storage, private AuditLogger $audit) {}

    /** Store an uploaded file privately and attach it to a tenant record. */
    public function attach(Model $owner, UploadedFile $file, ?string $category = null): Attachment
    {
        if (! in_array($file->getMimeType(), self::ALLOWED_MIMES, true)) {
            throw new InvalidArgumentException('This file type is not allowed.');
        }
        if ($file->getSize() > self::MAX_KB * 1024) {
            throw new InvalidArgumentException('Files must be 10 MB or smaller.');
        }

        $folder = Str::of(class_basename($owner))->snake()->plural().'/'.$owner->getKey();
        $name = Str::uuid().'.'.($file->guessExtension() ?: 'bin');
        $path = $this->storage->path($folder.'/'.$name);
        $this->storage->disk()->putFileAs(dirname($path), $file, basename($path));

        return $this->record($owner, $path, $file->getClientOriginalName(), $file->getMimeType(), $file->getSize(), $category);
    }

    /** Register a file that is already in the tenant's private folder (e.g. from a Filament upload). */
    public function register(Model $owner, string $storedPath, string $originalName, ?string $category = null): Attachment
    {
        if (! $this->storage->ownsPath($storedPath) || ! $this->storage->disk()->exists($storedPath)) {
            throw new InvalidArgumentException('Invalid upload.');
        }
        $disk = $this->storage->disk();
        $mime = $disk->mimeType($storedPath) ?: null;
        if ($mime && ! in_array($mime, self::ALLOWED_MIMES, true)) {
            $disk->delete($storedPath);
            throw new InvalidArgumentException('This file type is not allowed.');
        }

        return $this->record($owner, $storedPath, $originalName, $mime, (int) $disk->size($storedPath), $category);
    }

    public function remove(Attachment $attachment): void
    {
        $this->audit->log('attachment.deleted', $attachment->attachable, null, null, [
            'attachment_id' => $attachment->id, 'name' => $attachment->original_name,
        ]);
        $attachment->delete(); // soft delete: file kept for audit/recovery
    }

    private function record(Model $owner, string $path, string $originalName, ?string $mime, int $size, ?string $category): Attachment
    {
        $attachment = $owner->attachments()->create([
            'category' => $category,
            'disk' => config('filesystems.tenant_disk', 'local'),
            'path' => $path,
            'original_name' => Str::limit($originalName, 250, ''),
            'mime_type' => $mime,
            'size' => $size,
            'uploaded_by' => auth()->id(),
        ]);

        $this->audit->log('attachment.added', $owner, null, null, ['attachment_id' => $attachment->id, 'name' => $attachment->original_name]);

        return $attachment;
    }
}
