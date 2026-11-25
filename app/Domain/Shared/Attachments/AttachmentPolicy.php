<?php

namespace App\Domain\Shared\Attachments;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Access to a document follows access to the record it is attached to. */
class AttachmentPolicy
{
    public function view(User $user, Attachment $attachment): bool
    {
        return $attachment->attachable !== null && Gate::forUser($user)->allows('view', $attachment->attachable);
    }

    public function delete(User $user, Attachment $attachment): bool
    {
        return $attachment->attachable !== null && Gate::forUser($user)->allows('update', $attachment->attachable);
    }
}
