<?php

namespace App\Domain\Tenancy;

use App\Domain\MasterData\ServiceCategoryProvisioner;
use App\Domain\Staff\RoleProvisioner;
use App\Domain\Tenancy\Models\Tenant;

/**
 * Everything a tenant needs to exist: default roles (+ newly introduced permissions) and default
 * master data. Idempotent: run on onboarding and after deploys via `php artisan tenants:provision`.
 */
class TenantProvisioner
{
    public function __construct(
        private RoleProvisioner $roles,
        private ServiceCategoryProvisioner $categories,
        private \App\Domain\Billing\TaxRateProvisioner $taxRates,
        private \App\Domain\Accounting\ChartProvisioner $chart,
        private \App\Domain\Expenses\ExpenseCategoryProvisioner $expenseCategories,
    ) {}

    public function provision(Tenant $tenant): void
    {
        $this->roles->provision($tenant);
        $this->categories->provision($tenant);
        $this->taxRates->provision($tenant);
        $this->chart->provision($tenant);
        $this->expenseCategories->provision($tenant);
    }
}
