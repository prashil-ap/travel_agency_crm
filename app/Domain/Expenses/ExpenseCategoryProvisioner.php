<?php

namespace App\Domain\Expenses;

use App\Domain\Accounting\Models\Account;
use App\Domain\Expenses\Models\ExpenseCategory;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

/**
 * Default expense categories mapped to the starter chart (idempotent, never overwrites edits).
 * Must run after ChartProvisioner. Categories whose account is missing are created unmapped.
 */
class ExpenseCategoryProvisioner
{
    /** group code => [name, [[code, name, account code], ...]] */
    public const DEFAULTS = [
        'office' => ['Office expenses', [
            ['rent', 'Rent', '6100'], ['electricity', 'Electricity', '6120'], ['water', 'Water', '6120'],
            ['internet', 'Internet', '6120'], ['telephone', 'Telephone', '6120'], ['office_supplies', 'Office supplies', '6130'],
            ['maintenance', 'Maintenance', '6130'], ['cleaning', 'Cleaning', '6130'],
        ]],
        'staff' => ['Staff expenses', [
            ['salaries', 'Salaries', '6110'], ['allowances', 'Allowances', '6110'], ['commissions', 'Staff commissions', '6110'],
            ['staff_visa', 'Staff visa costs', '6110'], ['medical', 'Medical', '6110'], ['staff_transport', 'Staff transport', '6170'],
        ]],
        'travel_ops' => ['Travel operations', [
            ['dummy_ticket_cost', 'Dummy ticket cost', '5110'], ['supplier_penalties', 'Supplier penalties', '5400'],
            ['reissue_charges', 'Reissue charges', '5410'], ['gds_fees', 'GDS / booking system fees', '6160'],
            ['portal_subscriptions', 'Portal subscriptions', '6160'], ['marketing', 'Marketing', '6140'],
        ]],
        'banking' => ['Banking', [
            ['bank_charges', 'Bank charges', '6150'], ['card_fees', 'Card processing fees', '6150'],
            ['transfer_fees', 'Transfer fees', '6150'],
        ]],
        'other' => ['Other', [
            ['government_fees', 'Government fees', '6900'], ['licences', 'Licences', '6900'],
            ['software', 'Software', '6160'], ['miscellaneous', 'Miscellaneous', '6900'],
        ]],
    ];

    public function __construct(private TenantContext $context) {}

    public function provision(Tenant $tenant): void
    {
        $this->context->run($tenant, function () {
            $accounts = Account::pluck('id', 'code');
            $g = 0;
            foreach (self::DEFAULTS as $groupCode => [$groupName, $items]) {
                $group = $this->ensure($groupCode, ['name' => $groupName, 'is_group' => true, 'sort_order' => (++$g) * 100]);
                foreach ($items as $i => [$code, $name, $accountCode]) {
                    $this->ensure($code, [
                        'name' => $name, 'parent_id' => $group->id, 'account_id' => $accounts[$accountCode] ?? null,
                        'sort_order' => $g * 100 + $i + 1,
                    ]);
                }
            }
        });
    }

    private function ensure(string $code, array $attributes): ExpenseCategory
    {
        $category = ExpenseCategory::firstOrNew(['code' => $code]);
        if (! $category->exists) {
            $category->fill($attributes);
            $category->is_system = true;
            $category->save();
        }

        return $category;
    }
}
