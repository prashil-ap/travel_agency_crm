<?php

namespace App\Domain\Platform\Services;

use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Model;

class PlatformAudit
{
    public function log(string $action, ?Model $subject = null, ?Tenant $tenant = null, array $properties = []): PlatformAuditLog
    {
        $request = app()->runningInConsole() ? null : request();

        return PlatformAuditLog::create([
            'user_id' => auth()->id(),
            'tenant_id' => $tenant?->getKey() ?? match (true) {
                $subject instanceof Tenant => $subject->getKey(),
                $subject !== null && array_key_exists('tenant_id', $subject->getAttributes()) => $subject->getAttributes()['tenant_id'],
                default => null,
            },
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'properties' => $properties ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 512) : null,
        ]);
    }
}
