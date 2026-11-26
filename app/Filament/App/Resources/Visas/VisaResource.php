<?php

namespace App\Filament\App\Resources\Visas;

use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Traveller;
use App\Domain\TravelServices\Enums\VisaStatus;
use App\Filament\App\Resources\Visas\Pages;
use App\Filament\App\Support\Countries;
use App\Filament\App\Support\Services\ServiceBookingResource;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;

class VisaResource extends ServiceBookingResource
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Visas';

    protected static ?string $slug = 'visas';

    public static function module(): Module
    {
        return Module::Visas;
    }

    public static function dateLabels(): array
    {
        return ['Service date', 'Travel date (optional)'];
    }

    public static function detailFields(): array
    {
        return [
            Select::make('traveller_id')->label('Saved traveller')
                ->options(fn ($get) => ($cid = $get('../customer_id')) ? Traveller::where('customer_id', $cid)->get()->mapWithKeys(fn ($t) => [$t->id => $t->full_name]) : []),
            TextInput::make('applicant_name')->required()->maxLength(255),
            Select::make('applicant_nationality')->label('Nationality')->options(Countries::options())->searchable(),
            TextInput::make('passport_number')->maxLength(20)->alphaNum(),
            Select::make('destination_country')->label('Visa for')->options(Countries::options())->searchable()->required(),
            TextInput::make('visa_type')->required()->maxLength(60)->placeholder(__('Tourist 30 days, Business, Umrah...')),
            Select::make('entry_type')->options(['single' => 'Single entry', 'multiple' => 'Multiple entry'])->default('single')->required(),
            TextInput::make('duration_days')->label('Duration (days)')->integer()->minValue(1),
            DatePicker::make('application_date')->required()->default(now()),
            Repeater::make('required_documents')->label('Required documents')->columnSpanFull()->defaultItems(0)
                ->schema([TextInput::make('name')->required()->maxLength(120), Toggle::make('received')])->columns(2)->collapsible(),
        ];
    }

    public static function detailEntries(): array
    {
        return [
            TextEntry::make('visaApplication.applicant_name')->label('Applicant'),
            TextEntry::make('visaApplication.applicant_nationality')->label('Nationality')->formatStateUsing(fn ($state) => Countries::name($state))->placeholder('-'),
            TextEntry::make('visaApplication.destination_country')->label('Visa for')->formatStateUsing(fn ($state) => Countries::name($state)),
            TextEntry::make('visaApplication.visa_type')->label('Visa type'),
            TextEntry::make('visaApplication.entry_type')->label('Entry')->formatStateUsing(fn ($state) => ucfirst($state)),
            TextEntry::make('visaApplication.application_status')->label('Application status')->badge()
                ->formatStateUsing(fn (?VisaStatus $state) => $state?->label())->color(fn (?VisaStatus $state) => $state?->color() ?? 'gray'),
            TextEntry::make('visaApplication.application_date')->label('Applied')->date(),
            TextEntry::make('visaApplication.government_reference')->label('Government / supplier ref.')->placeholder('-')->copyable(),
            TextEntry::make('visaApplication.valid_until')->label('Valid')->placeholder('-')
                ->formatStateUsing(fn ($state, $record) => ($record->visaApplication->valid_from?->format('d M Y') ?? '?').' – '.$state?->format('d M Y')),
            RepeatableEntry::make('visaApplication.required_documents')->label('Required documents')->columnSpanFull()->columns(2)
                ->schema([TextEntry::make('name')->hiddenLabel(), IconEntry::make('received')->hiddenLabel()->boolean()])
                ->placeholder(__('None listed')),
        ];
    }

    public static function detailColumns(): array
    {
        return [
            TextColumn::make('visaApplication.applicant_name')->label('Applicant')->searchable(),
            TextColumn::make('visaApplication.destination_country')->label('For'),
            TextColumn::make('visaApplication.application_status')->label('Visa')->badge()
                ->formatStateUsing(fn (?VisaStatus $state) => $state?->label())->color(fn (?VisaStatus $state) => $state?->color() ?? 'gray'),
            TextColumn::make('visaApplication.valid_until')->label('Valid until')->date()->placeholder('-'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVisas::route('/'),
            'create' => Pages\CreateVisa::route('/create'),
            'view' => Pages\ViewVisa::route('/{record}'),
            'edit' => Pages\EditVisa::route('/{record}/edit'),
        ];
    }
}
