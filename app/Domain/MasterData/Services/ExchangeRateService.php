<?php

namespace App\Domain\MasterData\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Models\ExchangeRate;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Converts foreign amounts to the tenant's base currency using the latest manual rate effective
 * on or before the transaction date. Callers store the returned rate with the transaction.
 */
class ExchangeRateService
{
    public function __construct(private TenantContext $context, private AuditLogger $audit) {}

    public function baseCurrency(): string
    {
        return $this->context->getOrFail()->base_currency;
    }

    /** Rate as a string: 1 {currency} = rate {base}. */
    public function rateFor(string $currency, CarbonInterface|string|null $date = null): string
    {
        $currency = strtoupper($currency);
        if ($currency === $this->baseCurrency()) {
            return '1.00000000';
        }
        $date = Carbon::parse($date ?? now())->toDateString();

        $rate = ExchangeRate::where('currency', $currency)
            ->where('base_currency', $this->baseCurrency())
            ->whereDate('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->value('rate');

        return $rate ?? throw new MissingExchangeRate("No {$currency} → {$this->baseCurrency()} exchange rate on or before {$date}. Add one under Settings → Exchange rates.");
    }

    /** @return array{rate:string, base_amount:string, base_currency:string} */
    public function toBase(string|int|float $amount, string $currency, CarbonInterface|string|null $date = null): array
    {
        $rate = $this->rateFor($currency, $date);
        $base = $this->baseCurrency();

        return [
            'rate' => $rate,
            'base_amount' => Money::round(Money::mul($amount, $rate), Currency::decimalsFor($base)),
            'base_currency' => $base,
        ];
    }

    /** Create or replace the rate for a given day (audited). */
    public function setRate(string $currency, string|int|float $rate, CarbonInterface|string $effectiveDate, ?string $notes = null): ExchangeRate
    {
        $currency = strtoupper($currency);
        $base = $this->baseCurrency();
        $rate = Money::normalize($rate);

        if ($currency === $base) {
            throw new InvalidArgumentException('The base currency does not need an exchange rate.');
        }
        if (! Currency::whereKey($currency)->where('is_active', true)->exists()) {
            throw new InvalidArgumentException("Unknown currency {$currency}.");
        }
        if (bccomp($rate, '0', 8) <= 0) {
            throw new InvalidArgumentException('Exchange rate must be greater than zero.');
        }
        $date = Carbon::parse($effectiveDate)->toDateString();

        return DB::transaction(function () use ($currency, $base, $rate, $date, $notes) {
            $existing = ExchangeRate::where(['currency' => $currency, 'base_currency' => $base])->whereDate('effective_date', $date)->lockForUpdate()->first();
            $old = $existing?->rate;

            $record = $existing ?? new ExchangeRate(['currency' => $currency, 'base_currency' => $base, 'effective_date' => $date]);
            $record->fill(['rate' => bcadd($rate, '0', 8), 'notes' => $notes, 'created_by' => $record->created_by ?? auth()->id()])->save();

            $this->audit->log($existing ? 'exchange_rate.updated' : 'exchange_rate.created', $record,
                $existing ? ['rate' => $old] : null,
                ['currency' => $currency, 'rate' => $record->rate, 'effective_date' => $date]);

            return $record;
        });
    }
}
