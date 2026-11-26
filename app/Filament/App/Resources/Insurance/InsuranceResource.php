<?php

namespace App\Filament\App\Resources\Insurance;

use App\Domain\Modules\Module;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

class InsuranceResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Insurance';

    protected static ?string $slug = 'insurance';

    public static function module(): Module
    {
        return Module::Insurance;
    }

    public static function dateLabels(): array
    {
        return ['Cover starts', 'Cover ends'];
    }

    public static function detailFields(): array
    {
        return [
            TextInput::make('plan_name')->required()->maxLength(255),
            TextInput::make('policy_number')->maxLength(60),
            TextInput::make('coverage_area')->maxLength(60)->placeholder(__('GCC, Schengen, Worldwide excl. USA...')),
            TextInput::make('insured_count')->label('People insured')->integer()->minValue(1)->default(1)->required(),
        ];
    }

    public static function detailEntries(): array
    {
        return [
            TextEntry::make('insurancePolicy.plan_name')->label('Plan'),
            TextEntry::make('insurancePolicy.policy_number')->label('Policy no.')->placeholder('-')->copyable(),
            TextEntry::make('insurancePolicy.coverage_area')->label('Coverage')->placeholder('-'),
            TextEntry::make('insurancePolicy.insured_count')->label('People insured'),
        ];
    }

    public static function detailColumns(): array
    {
        return [
            TextColumn::make('insurancePolicy.plan_name')->label('Plan')->limit(25),
            TextColumn::make('insurancePolicy.policy_number')->label('Policy no.')->searchable()->placeholder('-'),
            TextColumn::make('end_date')->label('Cover ends')->date(),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInsurances::route('/'),
            'create' => Pages\CreateInsurance::route('/create'),
            'view' => Pages\ViewInsurance::route('/{record}'),
            'edit' => Pages\EditInsurance::route('/{record}/edit'),
        ];
    }
}
