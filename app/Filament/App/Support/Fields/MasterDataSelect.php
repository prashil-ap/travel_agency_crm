<?php

namespace App\Filament\App\Support\Fields;

use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\MasterData\Services\MasterDataSearch;
use Filament\Forms\Components\Select;

/**
 * Server-side autocomplete selects for booking/ticket forms (Phase 7). Search by name, city,
 * IATA or ICAO; results ranked by exact code match and this tenant's selection frequency.
 * Validation only accepts records visible to the tenant (platform + own custom, active).
 * Selection frequency is recorded by the booking service when a booking is saved.
 */
final class MasterDataSelect
{
    public static function airline(string $name = 'airline_id', string $label = 'Airline'): Select
    {
        return Select::make($name)->label($label)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => app(MasterDataSearch::class)->airlines($search))
            ->options(fn () => app(MasterDataSearch::class)->airlines(''))
            ->getOptionLabelUsing(fn ($value) => Airline::find($value)?->label())
            ->rule(fn () => function ($attribute, $value, $fail) {
                if ($value && ! Airline::whereKey($value)->where('is_active', true)->exists()) {
                    $fail('Select a valid airline.');
                }
            });
    }

    public static function airport(string $name, string $label): Select
    {
        return Select::make($name)->label($label)
            ->searchable()
            ->getSearchResultsUsing(fn (string $search) => app(MasterDataSearch::class)->airports($search))
            ->options(fn () => app(MasterDataSearch::class)->airports(''))
            ->getOptionLabelUsing(fn ($value) => Airport::find($value)?->label())
            ->rule(fn () => function ($attribute, $value, $fail) {
                if ($value && ! Airport::whereKey($value)->where('is_active', true)->exists()) {
                    $fail('Select a valid airport.');
                }
            });
    }
}
