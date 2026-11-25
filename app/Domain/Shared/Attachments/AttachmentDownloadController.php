<?php

namespace App\Domain\Shared\Attachments;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves private documents. Requires ALL of: valid unexpired signature, logged-in user, active
 * membership of the owning tenant with an access-granting subscription, and the 'view' policy
 * on the record the file is attached to. Any failure returns 404 (no existence leak).
 */
class AttachmentDownloadController
{
    public function __invoke(Request $request, int $attachment, TenantContext $context): StreamedResponse
    {
        $record = Attachment::withoutGlobalScopes()->whereNull('deleted_at')->find($attachment) ?? abort(404);
        $tenant = Tenant::find($record->tenant_id) ?? abort(404);
        $user = $request->user();

        abort_unless($user && $user->canAccessTenant($tenant) && $tenant->hasActiveAccess(), 404);

        return $context->run($tenant, function () use ($record, $user) {
            $record = Attachment::findOrFail($record->id); // reload inside tenant scope
            abort_unless(Gate::forUser($user)->allows('view', $record), 404);

            return Storage::disk($record->disk)->download($record->getRawOriginal('path'), $record->original_name, [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }
}
