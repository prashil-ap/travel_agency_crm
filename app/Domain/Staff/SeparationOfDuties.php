<?php

namespace App\Domain\Staff;

use App\Domain\Staff\Exceptions\SelfApprovalNotAllowed;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * "Users must not approve their own financial entries." Every verification / approval action
 * (Phase 15 onwards) calls assertNotCreator() before changing state.
 */
class SeparationOfDuties
{
    public function isCreator(User $user, Model $entry, string $creatorColumn = 'created_by'): bool
    {
        $creator = $entry->getAttribute($creatorColumn);

        return $creator !== null && (int) $creator === (int) $user->getKey();
    }

    /** @throws SelfApprovalNotAllowed */
    public function assertNotCreator(User $user, Model $entry, string $creatorColumn = 'created_by'): void
    {
        if ($this->isCreator($user, $entry, $creatorColumn)) {
            throw new SelfApprovalNotAllowed('You cannot approve, reject or verify an entry you created.');
        }
    }
}
