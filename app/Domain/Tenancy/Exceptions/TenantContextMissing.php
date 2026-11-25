<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

class TenantContextMissing extends RuntimeException
{
    public function __construct(string $message = 'No tenant context is set; tenant-owned data cannot be accessed or created.')
    {
        parent::__construct($message);
    }
}
