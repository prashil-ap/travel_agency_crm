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
            'tenant_id' => $tenant?->getKey() ?? ($subject instanceof Tenant ? $subject->getKey() : $subject?->getAttribute('tenant_id')),
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'properties' => $properties ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 512) : null,
        ]);
    }
}
