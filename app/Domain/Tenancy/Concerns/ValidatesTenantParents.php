<?php

namespace App\Domain\Tenancy\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Foreign keys do not know about tenants. For each parent declared in tenantParents(), verify on
 * save that the referenced row is visible in the current tenant scope, so a crafted id can
 * never link a record to another tenant's data.
 *
 *   protected function tenantParents(): array { return ['customer_id' => Customer::class]; }
 */
trait ValidatesTenantParents
{
    /** @return array<string, class-string<Model>> */
    abstract protected function tenantParents(): array;

    public static function bootValidatesTenantParents(): void
    {
        static::saving(function (Model $model) {
            foreach ($model->tenantParents() as $column => $class) {
                $id = $model->getAttribute($column);
                if ($id !== null && $model->isDirty($column) && ! $class::query()->whereKey($id)->exists()) {
                    throw new LogicException("Referenced {$column} does not belong to the current tenant.");
                }
            }
        });
    }
}
