<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingRuleViolation;
use App\Domain\Shared\Money\Money;

/**
 * Line and document arithmetic (decimal strings, never floats).
 *   line_subtotal = round(qty × unit_price, d) − discount
 *   tax_amount    = round(line_subtotal × rate / 100, d)       (tax per line, then summed)
 *   line_total    = line_subtotal + tax_amount
 * d = minor units of the document currency (OMR = 3).
 */
final class DocumentCalculator
{
    /** @return array{line_subtotal:string, tax_amount:string, line_total:string, gross:string} */
    public static function line(string|int|float $qty, string|int|float $price, string|int|float $discount, string|int|float $taxRate, int $decimals): array
    {
        $qty = Money::normalize($qty);
        $price = Money::normalize($price);
        $discount = Money::round($discount, $decimals);
        $taxRate = Money::normalize($taxRate);

        if (Money::compare($qty, '0') <= 0) {
            throw new BillingRuleViolation('Quantity must be greater than zero.');
        }
        if (Money::compare($price, '0') < 0 || Money::compare($discount, '0') < 0 || Money::compare($taxRate, '0') < 0) {
            throw new BillingRuleViolation('Prices, discounts and tax rates cannot be negative.');
        }

        $gross = Money::round(Money::mul($qty, $price), $decimals);
        if (Money::compare($discount, $gross) > 0) {
            throw new BillingRuleViolation('A discount cannot be larger than the line amount.');
        }

        $subtotal = Money::round(Money::sub($gross, $discount), $decimals);
        $tax = Money::round(bcdiv(Money::mul($subtotal, $taxRate), '100', 10), $decimals);

        return [
            'gross' => $gross,
            'line_subtotal' => $subtotal,
            'tax_amount' => $tax,
            'line_total' => Money::round(Money::add($subtotal, $tax), $decimals),
        ];
    }

    /**
     * @param  iterable<array{gross:string, discount_amount:string, tax_amount:string, line_total:string}>  $lines
     * @return array{subtotal:string, discount_total:string, tax_total:string, total:string}
     */
    public static function totals(iterable $lines, int $decimals): array
    {
        $sub = $disc = $tax = $total = '0';
        foreach ($lines as $l) {
            $sub = Money::add($sub, $l['gross']);
            $disc = Money::add($disc, $l['discount_amount']);
            $tax = Money::add($tax, $l['tax_amount']);
            $total = Money::add($total, $l['line_total']);
        }

        return [
            'subtotal' => Money::round($sub, $decimals),
            'discount_total' => Money::round($disc, $decimals),
            'tax_total' => Money::round($tax, $decimals),
            'total' => Money::round($total, $decimals),
        ];
    }
}
