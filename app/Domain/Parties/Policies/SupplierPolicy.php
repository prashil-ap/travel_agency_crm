<?php

namespace App\Domain\Parties\Policies;

use App\Domain\Staff\Policies\PermissionPolicy;

class SupplierPolicy extends PermissionPolicy
{
    protected function prefix(): string
    {
        return 'suppliers';
    }
}
