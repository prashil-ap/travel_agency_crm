<?php

namespace App\Domain\Flights\Policies;

use App\Domain\Flights\Enums\BookingStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\BookingPassenger;
use App\Domain\Staff\Policies\PermissionPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Bookings, passengers and tickets share the 'bookings.*' permissions. */
class BookingPolicy extends PermissionPolicy
{
    protected function prefix(): string
    {
        return 'bookings';
    }

    /** Only draft bookings (no tickets issued) can be deleted. */
    public function delete(User $user, Model $model): bool
    {
        if (! parent::delete($user, $model) && ! ($model instanceof BookingPassenger && $user->can('bookings.update'))) {
            return false;
        }

        return match (true) {
            $model instanceof Booking => $model->status === BookingStatus::Draft && ! $model->tickets()->exists(),
            $model instanceof BookingPassenger => ! $model->tickets()->exists(),
            default => false, // tickets and segments are never deleted
        };
    }

    public function cancel(User $user): bool
    {
        return $user->can('bookings.cancel');
    }

    public function reissue(User $user): bool
    {
        return $user->can('bookings.reissue');
    }

    public function refund(User $user): bool
    {
        return $user->can('bookings.refund');
    }
}
