<?php

namespace App\Domain\Accounting\Policies;

use App\Domain\Accounting\Models\PostingRequest;
use App\Models\User;

/** Anyone in accounting can see the queue; only verifiers act (in PostingGateway). Never edited or deleted. */
class PostingRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('accounting.verify') || $user->can('accounting.view');
    }

    public function view(User $user, PostingRequest $request): bool
    {
        return $this->viewAny($user) || (int) $request->created_by === (int) $user->id;
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PostingRequest $request): bool
    {
        return false;
    }

    public function delete(User $user, PostingRequest $request): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
