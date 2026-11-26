<?php

namespace App\Domain\Accounting;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Exceptions\PostingRejected;

/**
 * Configurable posting targets. Business modules never hard-code account codes: they ask for a
 * key ("sales.flight") and the tenant's mapping decides the account.
 */
final class AccountKeys
{
    /** key => default account code */
    public const DEFAULTS = [
        'cash' => '1110',
        'bank' => '1120',
        'receivables' => '1200',
        'supplier_advances' => '1210',
        'vat_input' => '1300',
        'payables' => '2100',
        'accrued_expenses' => '2500',
        'customer_advances' => '2200',
        'vat_output' => '2300',
        'retained_earnings' => '3200',
        'opening_equity' => '3900',
        'sales.flight' => '4100',
        'sales.dummy_ticket' => '4110',
        'sales.hotels' => '4200',
        'sales.visas' => '4210',
        'sales.tours' => '4220',
        'sales.holidays' => '4220',
        'sales.insurance' => '4230',
        'sales.transport' => '4240',
        'sales.service_fee' => '4300',
        'sales.other' => '4900',
        'income.cancellation_charges' => '4400',
        'income.reissue_charges' => '4410',
        'income.commission' => '4500',
        'income.fx_gain' => '4950',
        'cost.flight' => '5100',
        'cost.dummy_ticket' => '5110',
        'cost.hotels' => '5200',
        'cost.visas' => '5210',
        'cost.tours' => '5220',
        'cost.holidays' => '5220',
        'cost.insurance' => '5230',
        'cost.transport' => '5240',
        'cost.cancellation_charges' => '5400',
        'cost.reissue_charges' => '5410',
        'expense.bank_charges' => '6150',
        'expense.fx_loss' => '6950',
    ];

    public const LABELS = [
        'cash' => 'Cash', 'bank' => 'Bank (default)', 'receivables' => 'Customer receivables',
        'supplier_advances' => 'Supplier advances', 'vat_input' => 'VAT input', 'payables' => 'Supplier payables',
        'customer_advances' => 'Customer advances', 'vat_output' => 'VAT output', 'retained_earnings' => 'Retained earnings',
        'opening_equity' => 'Opening balance equity', 'accrued_expenses' => 'Accrued expenses',
    ];

    public static function label(string $key): string
    {
        return self::LABELS[$key] ?? ucfirst(str_replace(['.', '_'], [' – ', ' '], $key));
    }

    /** Resolve a key to an active, postable account of the current tenant. */
    public static function account(string $key): Account
    {
        $account = AccountMapping::where('key', $key)->with('account')->first()?->account;

        if (! $account || ! $account->is_active || $account->is_group) {
            throw new PostingRejected("No active posting account is mapped for \"".self::label($key)."\". Set it under Accounting → Account mappings.");
        }

        return $account;
    }
}
