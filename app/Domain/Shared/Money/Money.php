<?php

namespace App\Domain\Shared\Money;

use InvalidArgumentException;

/**
 * Decimal-string arithmetic for money (bcmath). Never use floats for financial values.
 * Rounding is half-up (away from zero) to the currency's minor units.
 */
final class Money
{
    private const SCALE = 10; // internal working precision

    public static function normalize(string|int|float $value): string
    {
        if (is_float($value)) {
            // Floats are only accepted from form inputs; convert via string with enough precision.
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }
        $value = trim((string) $value);
        if (! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new InvalidArgumentException("Invalid decimal amount: {$value}");
        }

        return $value;
    }

    public static function round(string|int|float $value, int $decimals): string
    {
        $value = self::normalize($value);
        $offset = '0.'.str_repeat('0', $decimals).'5';
        $result = bccomp($value, '0', self::SCALE) >= 0
            ? bcadd($value, $offset, $decimals)
            : bcsub($value, $offset, $decimals);

        return $result === '-'.bcadd('0', '0', $decimals) ? bcadd('0', '0', $decimals) : $result;
    }

    public static function mul(string|int|float $a, string|int|float $b): string
    {
        return bcmul(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function add(string|int|float ...$values): string
    {
        return array_reduce($values, fn ($carry, $v) => bcadd($carry, self::normalize($v), self::SCALE), '0');
    }

    public static function sub(string|int|float $a, string|int|float $b): string
    {
        return bcsub(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function compare(string|int|float $a, string|int|float $b): int
    {
        return bccomp(self::normalize($a), self::normalize($b), self::SCALE);
    }

    public static function format(string $amount, string $currency, int $decimals): string
    {
        $rounded = self::round($amount, $decimals);
        [$int, $frac] = array_pad(explode('.', ltrim($rounded, '-')), 2, '');

        return (str_starts_with($rounded, '-') ? '-' : '').$currency.' '.number_format((int) $int).($decimals ? '.'.$frac : '');
    }
}
