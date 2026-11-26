<?php

namespace App\Filament\App\Resources\TaxRates;

use App\Domain\Billing\Models\TaxRate;
use App\Filament\App\Resources\TaxRates\Pages\ManageTaxRates;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class TaxRateResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    protected static ?string $model = TaxRate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Configuration';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Tax rates';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name')->required()->maxLength(60),
            TextInput::make('code')->required()->maxLength(20)->alphaDash()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', app(\App\Domain\Tenancy\TenantContext::class)->id())),
            TextInput::make('rate')->label('Rate (%)')->required()->numeric()->minValue(0)->maxValue(100)->step('0.0001')
                ->helperText(__('Changing a rate never alters issued documents: each line keeps the rate it used.')),
            Toggle::make('is_default')->label('Default for new lines'),
            Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('code')->badge()->color('gray'),
                TextColumn::make('rate')->suffix('%'),
                IconColumn::make('is_default')->label('Default')->boolean(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->recordActions([EditAction::make()->after(fn (TaxRate $record) => static::singleDefault($record))]);
    }

    /** Keep exactly one default rate. */
    public static function singleDefault(TaxRate $record): void
    {
        if ($record->is_default) {
            TaxRate::whereKeyNot($record->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    public static function getPages(): array
    {
        return ['index' => ManageTaxRates::route('/')];
    }
}
