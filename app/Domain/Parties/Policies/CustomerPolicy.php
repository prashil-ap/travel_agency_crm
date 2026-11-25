<?php

namespace App\Domain\Parties\Policies;

use App\Domain\Staff\Policies\PermissionPolicy;

/** Also used for CustomerContact and Traveller: they are part of the customer record. */
class CustomerPolicy extends PermissionPolicy
{
    protected function prefix(): string
    {
        return 'customers';
    }
}
