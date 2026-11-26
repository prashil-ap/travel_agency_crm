<?php

namespace App\Filament\App\Resources\Suppliers;

use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Enums\SupplierType;
use App\Domain\Parties\Models\Supplier;
use App\Filament\App\Resources\Suppliers\Pages\CreateSupplier;
use App\Filament\App\Resources\Suppliers\Pages\EditSupplier;
use App\Filament\App\Resources\Suppliers\Pages\ListSuppliers;
use App\Filament\App\Resources\Suppliers\Pages\ViewSupplier;
use App\Filament\App\Support\Countries;
use App\Filament\App\Support\DocumentsRelationManager;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SupplierResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Supplier::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Contacts';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function requiredModule(): Module
    {
        return Module::Suppliers;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'name', 'contact_person', 'phone', 'email'];
    }

    private static function typeOptions(): array
    {
        return collect(SupplierType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Supplier')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(255),
                Select::make('type')->options(self::typeOptions())->required(),
                TextInput::make('contact_person')->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(40),
                TextInput::make('email')->email()->maxLength(255),
                TextInput::make('tax_number')->label('VAT / tax no.')->maxLength(60),
                Select::make('status')->options(collect(PartyStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->default(PartyStatus::Active->value)->required(),
            ]),
            Section::make('Address')->columns(3)->collapsible()->schema([
                Textarea::make('address')->columnSpanFull()->rows(2),
                TextInput::make('city')->maxLength(100),
                Select::make('country')->options(Countries::options())->searchable(),
            ]),
            Section::make('Terms')->columns(3)->schema([
                Select::make('currency')->options(['OMR' => 'OMR', 'AED' => 'AED', 'SAR' => 'SAR', 'QAR' => 'QAR', 'BHD' => 'BHD', 'KWD' => 'KWD', 'USD' => 'USD', 'EUR' => 'EUR'])
                    ->default('OMR')->required(),
                TextInput::make('payment_terms_days')->integer()->minValue(0)->maxValue(365)->default(0)->suffix('days'),
                Toggle::make('credit_enabled')->label('Supplier gives us credit')->live(),
                TextInput::make('credit_limit')->label('Credit limit from supplier')->numeric()->minValue(0)->step('0.001')->default('0.000')
                    ->visible(fn (Get $get) => (bool) $get('credit_enabled')),
            ]),
            Section::make('Bank details')->description(__('Stored encrypted.'))->collapsed()->schema([
                Textarea::make('bank_details')->hiddenLabel()->rows(3)->maxLength(2000),
            ]),
            Textarea::make('notes')->columnSpanFull()->rows(3),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Supplier')->columnSpan(2)->columns(2)->schema([
                TextEntry::make('code'),
                TextEntry::make('type')->badge()->formatStateUsing(fn (SupplierType $state) => $state->label()),
                TextEntry::make('name'),
                TextEntry::make('contact_person')->placeholder('-'),
                TextEntry::make('phone')->placeholder('-'),
                TextEntry::make('email')->placeholder('-'),
                TextEntry::make('tax_number')->label('VAT / tax no.')->placeholder('-'),
                TextEntry::make('address')->placeholder('-')->formatStateUsing(fn ($state, Supplier $record) => trim(implode(', ', array_filter([$state, $record->city, Countries::name($record->country)])))),
                TextEntry::make('status')->badge()->formatStateUsing(fn (PartyStatus $state) => $state->label()),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Terms')->columnSpan(1)->schema([
                TextEntry::make('currency'),
                TextEntry::make('payment_terms_days')->suffix(' days'),
                IconEntry::make('credit_enabled')->label('Credit from supplier')->boolean(),
                TextEntry::make('credit_limit')->formatStateUsing(fn ($state, Supplier $record) => "{$record->currency} {$state}")
                    ->visible(fn (Supplier $record) => $record->credit_enabled),
                TextEntry::make('bank_details')->placeholder('-')
                    ->visible(fn (Supplier $record) => Gate::allows('update', $record)),
                TextEntry::make('balance_note')->hiddenLabel()->color('gray')
                    ->state('Outstanding payables are calculated from the supplier ledger once accounting is enabled.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('code')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable()->description(fn (Supplier $record) => $record->contact_person),
                TextColumn::make('type')->badge()->formatStateUsing(fn (SupplierType $state) => $state->label()),
                TextColumn::make('phone')->searchable()->placeholder('-'),
                TextColumn::make('currency'),
                TextColumn::make('payment_terms_days')->label('Terms')->suffix(' d'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (PartyStatus $state) => $state->label())
                    ->color(fn (PartyStatus $state) => $state === PartyStatus::Active ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('type')->options(self::typeOptions()),
                SelectFilter::make('status')->options(collect(PartyStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])),
                TrashedFilter::make(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getRelations(): array
    {
        return [DocumentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSuppliers::route('/'),
            'create' => CreateSupplier::route('/create'),
            'view' => ViewSupplier::route('/{record}'),
            'edit' => EditSupplier::route('/{record}/edit'),
        ];
    }
}
