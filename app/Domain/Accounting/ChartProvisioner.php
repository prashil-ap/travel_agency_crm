<?php

namespace App\Domain\Accounting;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Services\PeriodService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Starter chart of accounts for a travel agency, default posting mappings and the current
 * fiscal year. Idempotent: missing accounts/mappings are added, nothing an organisation has
 * edited is overwritten. The chart is a sensible default, to be reviewed by the agency's accountant.
 */
class ChartProvisioner
{
    /** [code, name, type, subtype|null, parent code|null, is_group] */
    public const CHART = [
        ['1000', 'Assets', 'asset', null, null, true],
        ['1100', 'Cash and bank', 'asset', null, '1000', true],
        ['1110', 'Cash in hand', 'asset', 'cash', '1100', false],
        ['1120', 'Bank account', 'asset', 'bank', '1100', false],
        ['1200', 'Customer receivables', 'asset', 'receivable', '1000', false],
        ['1210', 'Supplier advances', 'asset', 'supplier_advance', '1000', false],
        ['1300', 'VAT input (recoverable)', 'asset', 'tax_input', '1000', false],
        ['1900', 'Other current assets', 'asset', null, '1000', false],

        ['2000', 'Liabilities', 'liability', null, null, true],
        ['2100', 'Supplier payables', 'liability', 'payable', '2000', false],
        ['2200', 'Customer advances', 'liability', 'customer_advance', '2000', false],
        ['2300', 'VAT output (payable)', 'liability', 'tax_output', '2000', false],
        ['2400', 'Other taxes payable', 'liability', null, '2000', false],
        ['2500', 'Accrued expenses', 'liability', null, '2000', false],

        ['3000', 'Equity', 'equity', null, null, true],
        ['3100', "Owner's capital", 'equity', null, '3000', false],
        ['3200', 'Retained earnings', 'equity', 'retained_earnings', '3000', false],
        ['3900', 'Opening balance equity', 'equity', 'opening_equity', '3000', false],

        ['4000', 'Income', 'income', null, null, true],
        ['4100', 'Ticket sales', 'income', null, '4000', false],
        ['4110', 'Dummy ticket income', 'income', null, '4000', false],
        ['4200', 'Hotel sales', 'income', null, '4000', false],
        ['4210', 'Visa service income', 'income', null, '4000', false],
        ['4220', 'Tour and holiday sales', 'income', null, '4000', false],
        ['4230', 'Insurance sales', 'income', null, '4000', false],
        ['4240', 'Transfer sales', 'income', null, '4000', false],
        ['4300', 'Service fees', 'income', null, '4000', false],
        ['4400', 'Cancellation charges received', 'income', null, '4000', false],
        ['4410', 'Reissue and amendment charges', 'income', null, '4000', false],
        ['4500', 'Commission income', 'income', null, '4000', false],
        ['4900', 'Other income', 'income', null, '4000', false],
        ['4950', 'Exchange gain', 'income', null, '4000', false],

        ['5000', 'Cost of sales', 'expense', null, null, true],
        ['5100', 'Ticket costs', 'expense', 'cost_of_sales', '5000', false],
        ['5110', 'Dummy ticket costs', 'expense', 'cost_of_sales', '5000', false],
        ['5200', 'Hotel costs', 'expense', 'cost_of_sales', '5000', false],
        ['5210', 'Visa costs', 'expense', 'cost_of_sales', '5000', false],
        ['5220', 'Tour and holiday costs', 'expense', 'cost_of_sales', '5000', false],
        ['5230', 'Insurance costs', 'expense', 'cost_of_sales', '5000', false],
        ['5240', 'Transfer costs', 'expense', 'cost_of_sales', '5000', false],
        ['5400', 'Ticket cancellation costs', 'expense', 'cost_of_sales', '5000', false],
        ['5410', 'Reissue charges paid', 'expense', 'cost_of_sales', '5000', false],

        ['6000', 'Operating expenses', 'expense', null, null, true],
        ['6100', 'Rent', 'expense', null, '6000', false],
        ['6110', 'Salaries and allowances', 'expense', null, '6000', false],
        ['6120', 'Utilities', 'expense', null, '6000', false],
        ['6130', 'Office expenses', 'expense', null, '6000', false],
        ['6140', 'Marketing', 'expense', null, '6000', false],
        ['6150', 'Bank charges', 'expense', null, '6000', false],
        ['6160', 'Software subscriptions', 'expense', null, '6000', false],
        ['6170', 'Transport', 'expense', null, '6000', false],
        ['6900', 'Miscellaneous expenses', 'expense', null, '6000', false],
        ['6950', 'Exchange loss', 'expense', null, '6000', false],
    ];

    public function __construct(private TenantContext $context, private PeriodService $periods) {}

    public function provision(Tenant $tenant): void
    {
        $this->context->run($tenant, function () use ($tenant) {
            DB::transaction(function () {
                $byCode = Account::pluck('id', 'code')->all();
                foreach (self::CHART as [$code, $name, $type, $subtype, $parent, $group]) {
                    if (isset($byCode[$code])) {
                        continue;
                    }
                    $account = new Account([
                        'code' => $code, 'name' => $name, 'type' => AccountType::from($type), 'subtype' => $subtype,
                        'parent_id' => $parent ? ($byCode[$parent] ?? null) : null, 'is_group' => $group,
                    ]);
                    $account->is_system = true;
                    $account->save();
                    $byCode[$code] = $account->id;
                }

                foreach (AccountKeys::DEFAULTS as $key => $code) {
                    if (isset($byCode[$code]) && ! AccountMapping::where('key', $key)->exists()) {
                        AccountMapping::create(['key' => $key, 'account_id' => $byCode[$code]]);
                    }
                }
            });

            $this->periods->ensureYearFor(now(), $tenant);
        });
    }
}
