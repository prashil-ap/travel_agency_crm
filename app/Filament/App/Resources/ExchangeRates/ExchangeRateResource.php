<?php

namespace App\Filament\App\Resources\ExchangeRates;

use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Models\ExchangeRate;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Resources\ExchangeRates\Pages\ManageExchangeRates;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class ExchangeRateResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = ExchangeRate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyDollar;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        $base = fn () => app(TenantContext::class)->getOrFail()->base_currency;

        return $schema->columns(2)->components([
            Select::make('currency')->required()->searchable()
                ->options(fn () => collect(Currency::options())->except($base())->all()),
            DatePicker::make('effective_date')->required()->default(now())->maxDate(now()->addYear()),
            TextInput::make('rate')->required()->numeric()->minValue(0.00000001)->step('0.00000001')
                ->prefix('1 unit =')->suffix(fn () => $base())
                ->helperText(__('Used for transactions dated on or after the effective date until a newer rate is entered.')),
            Textarea::make('notes')->rows(2)->maxLength(500),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('creator'))
            ->defaultSort('effective_date', 'desc')
            ->columns([
                TextColumn::make('currency')->badge()->searchable(),
                TextColumn::make('rate')->formatStateUsing(fn ($state, ExchangeRate $record) => "1 {$record->currency} = {$state} {$record->base_currency}"),
                TextColumn::make('effective_date')->date()->sortable(),
                TextColumn::make('creator.name')->label('Entered by')->placeholder('-'),
                TextColumn::make('notes')->limit(40)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')->since()->label('Last changed'),
            ])
            ->filters([SelectFilter::make('currency')->options(fn () => Currency::options())]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageExchangeRates::route('/')];
    }
}
