<?php

namespace App\Domain\Tenancy\Support;

use App\Domain\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Private, tenant-partitioned document storage (tenants/{id}/...). Files are never public;
 * downloads go through authorised controllers or short-lived temporary URLs.
 */
class TenantStorage
{
    public function __construct(private TenantContext $context) {}

    public function disk(): Filesystem
    {
        return Storage::disk(config('filesystems.tenant_disk', 'local'));
    }

    public function path(string $relative): string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');

        if ($relative === '' || str_contains($relative, '..')) {
            throw new InvalidArgumentException('Invalid tenant storage path.');
        }

        return 'tenants/'.$this->context->getOrFail()->getKey().'/'.$relative;
    }

    /** True only if the stored path lives inside the current tenant's folder. */
    public function ownsPath(string $storedPath): bool
    {
        return str_starts_with($storedPath, 'tenants/'.$this->context->getOrFail()->getKey().'/')
            && ! str_contains($storedPath, '..');
    }

    public function temporaryUrl(string $storedPath, DateTimeInterface $expiresAt): string
    {
        abort_unless($this->ownsPath($storedPath), 404);

        return $this->disk()->temporaryUrl($storedPath, $expiresAt);
    }
}
