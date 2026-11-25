<?php

namespace App\Domain\TravelServices\Policies;

use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingGuest;
use App\Domain\TravelServices\ServiceTypes;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Per-record checks use the record's module permissions (hotels.*, visas.*, ...). Class-level
 * checks (viewAny/create) are made by each module screen with its own permission.
 */
class ServiceBookingPolicy
{
    private function perm(Model $model, string $action): string
    {
        $booking = $model instanceof ServiceBookingGuest ? $model->serviceBooking : $model;

        return ServiceTypes::get($booking->module)->permission($action);
    }

    public function view(User $user, Model $model): bool
    {
        return $user->can($this->perm($model, 'view'));
    }

    public function update(User $user, Model $model): bool
    {
        return $user->can($this->perm($model, 'update'));
    }

    /** Only pending services with no financial history beyond creation may be deleted. */
    public function delete(User $user, Model $model): bool
    {
        if ($model instanceof ServiceBookingGuest) {
            return $user->can($this->perm($model, 'update'));
        }

        return $model instanceof ServiceBooking
            && $user->can($this->perm($model, 'delete'))
            && $model->status->value === 'pending'
            && ! $model->isPosted();
    }

    public function forceDelete(User $user, Model $model): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
