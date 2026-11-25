<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Models\TaxRate;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

/**
 * Starter tax rates. For Oman tenants: standard VAT 5%, zero-rated and exempt. Rates are
 * configuration only: which services are zero-rated or exempt must be confirmed by the
 * agency's tax adviser (no compliance is claimed).
 */
class TaxRateProvisioner
{
    public function __construct(private TenantContext $context) {}

    public function provision(Tenant $tenant): void
    {
        $this->context->run($tenant, function () use ($tenant) {
            if (TaxRate::exists()) {
                return; // never overwrite a tenant's tax setup
            }
            $rates = $tenant->country_code === 'OM'
                ? [['VAT 5%', 'VAT5', '5.0000', true], ['Zero-rated', 'ZERO', '0.0000', false], ['Exempt', 'EXEMPT', '0.0000', false]]
                : [['No tax', 'NONE', '0.0000', true]];

            foreach ($rates as [$name, $code, $rate, $default]) {
                TaxRate::create(['name' => $name, 'code' => $code, 'rate' => $rate, 'is_default' => $default]);
            }
        });
    }
}
