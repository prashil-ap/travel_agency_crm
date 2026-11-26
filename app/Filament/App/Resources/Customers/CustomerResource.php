<?php

namespace App\Filament\App\Resources\Customers;

use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Enums\CustomerType;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Models\Customer;
use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\EditCustomer;
use App\Filament\App\Resources\Customers\Pages\ListCustomers;
use App\Filament\App\Resources\Customers\Pages\ViewCustomer;
use App\Filament\App\Resources\Customers\RelationManagers\ContactsRelationManager;
use App\Filament\App\Resources\Customers\RelationManagers\TravellersRelationManager;
use App\Filament\App\Support\Countries;
use App\Filament\App\Support\DocumentsRelationManager;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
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
use UnitEnum;

class CustomerResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Contacts';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function requiredModule(): Module
    {
        return Module::Customers;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['code', 'name', 'phone', 'email'];
    }

    public static function form(Schema $schema): Schema
    {
        $corporate = fn (Get $get) => ($get('type') instanceof CustomerType ? $get('type') : CustomerType::tryFrom((string) $get('type'))) === CustomerType::Corporate;

        return $schema->components([
            Section::make('Customer')->columns(2)->schema([
                ToggleButtons::make('type')->options(collect(CustomerType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->inline()->required()->default(CustomerType::Individual->value)->live()
                    ->disabledOn('edit'),
                Select::make('status')->options(collect(PartyStatus::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()]))
                    ->default(PartyStatus::Active->value)->required(),
                TextInput::make('name')->label(fn (Get $get) => $corporate($get) ? 'Company name' : 'Full name')->required()->maxLength(255),
                TextInput::make('legal_name')->visible($corporate)->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(40),
                TextInput::make('email')->email()->maxLength(255),
                Select::make('nationality')->options(Countries::options())->searchable()->hidden($corporate),
                Select::make('currency')->options(['OMR' => 'OMR', 'AED' => 'AED', 'SAR' => 'SAR', 'QAR' => 'QAR', 'BHD' => 'BHD', 'KWD' => 'KWD', 'USD' => 'USD', 'EUR' => 'EUR'])
                    ->default('OMR')->required(),
            ]),
            Section::make('Company registration')->columns(2)->visible($corporate)->schema([
                TextInput::make('cr_number')->label('Commercial registration (CR) no.')->maxLength(60),
                TextInput::make('tax_number')->label('VAT / tax no.')->maxLength(60),
            ]),
            Section::make('Address')->columns(3)->collapsible()->schema([
                Textarea::make('address')->columnSpanFull()->rows(2),
                TextInput::make('city')->maxLength(100),
                Select::make('country')->options(Countries::options())->searchable()->default('OM'),
            ]),
            Textarea::make('notes')->columnSpanFull()->rows(3),
        ]);
    }

    /** Credit summary, computed once per request per customer. */
    public static function credit(Customer $customer): array
    {
        static $cache = null;
        $cache ??= new \WeakMap;

        return $cache[$customer] ??= app(\App\Domain\Parties\Services\CustomerCreditService::class)->summary($customer);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Customer')->columnSpan(2)->columns(2)->schema([
                TextEntry::make('code'),
                TextEntry::make('type')->badge()->formatStateUsing(fn (CustomerType $state) => $state->label()),
                TextEntry::make('name'),
                TextEntry::make('legal_name')->placeholder('-')->visible(fn (Customer $record) => $record->isCorporate()),
                TextEntry::make('phone')->placeholder('-'),
                TextEntry::make('email')->placeholder('-'),
                TextEntry::make('nationality')->placeholder('-')->formatStateUsing(fn ($state) => Countries::name($state))
                    ->hidden(fn (Customer $record) => $record->isCorporate()),
                TextEntry::make('cr_number')->label('CR no.')->placeholder('-')->visible(fn (Customer $record) => $record->isCorporate()),
                TextEntry::make('tax_number')->label('VAT / tax no.')->placeholder('-')->visible(fn (Customer $record) => $record->isCorporate()),
                TextEntry::make('address')->placeholder('-')->formatStateUsing(fn ($state, Customer $record) => trim(implode(', ', array_filter([$state, $record->city, Countries::name($record->country)])))),
                TextEntry::make('status')->badge()->formatStateUsing(fn (PartyStatus $state) => $state->label())
                    ->color(fn (PartyStatus $state) => $state === PartyStatus::Active ? 'success' : 'gray'),
                TextEntry::make('notes')->placeholder('-')->columnSpanFull(),
            ]),
            Section::make('Credit profile')->columnSpan(1)
                ->visible(fn () => app(ModuleAccess::class)->enabled(Module::Credit))
                ->schema([
                    IconEntry::make('credit_enabled')->label('Credit account')->boolean(),
                    TextEntry::make('credit_limit')->formatStateUsing(fn ($state, Customer $record) => "{$record->currency} {$state}"),
                    TextEntry::make('payment_terms_days')->suffix(' days'),
                    TextEntry::make('credit_status')->badge()
                        ->formatStateUsing(fn (CreditStatus $state) => $state->label())
                        ->color(fn (CreditStatus $state) => $state->color()),
                    TextEntry::make('credit_hold_reason')->placeholder('-')->visible(fn (Customer $record) => $record->credit_status !== CreditStatus::Active),
                    TextEntry::make('credit_exposure')->label('Outstanding (net of unapplied payments)')
                        ->state(fn (Customer $record) => static::credit($record)['exposure'])->weight('bold'),
                    TextEntry::make('credit_overdue')->label('Overdue')->color('danger')
                        ->state(fn (Customer $record) => static::credit($record)['overdue']),
                    TextEntry::make('credit_available')->label('Available credit')
                        ->visible(fn (Customer $record) => $record->credit_enabled)
                        ->state(fn (Customer $record) => static::credit($record)['available'])
                        ->color(fn (Customer $record) => (float) static::credit($record)['available'] < 0 ? 'danger' : 'success'),
                    TextEntry::make('credit_utilisation')->label('Utilisation')
                        ->visible(fn (Customer $record) => $record->credit_enabled && static::credit($record)['utilisation'] !== null)
                        ->state(fn (Customer $record) => static::credit($record)['utilisation'].'%'),
                    TextEntry::make('balance_note')->hiddenLabel()->color('gray')
                        ->state('Amounts are in the base currency, from issued invoices, debit notes, receipts and credit notes.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('code')->searchable()->sortable(),
                TextColumn::make('name')->searchable()->sortable()->description(fn (Customer $record) => $record->email),
                TextColumn::make('type')->badge()->formatStateUsing(fn (CustomerType $state) => $state->label()),
                TextColumn::make('phone')->searchable(),
                TextColumn::make('credit_status')->label('Credit')->badge()
                    ->formatStateUsing(fn (CreditStatus $state, Customer $record) => $record->credit_enabled ? $state->label() : 'Cash only')
                    ->color(fn (CreditStatus $state, Customer $record) => $record->credit_enabled ? $state->color() : 'gray')
                    ->visible(fn () => app(ModuleAccess::class)->enabled(Module::Credit)),
                TextColumn::make('status')->badge()->formatStateUsing(fn (PartyStatus $state) => $state->label())
                    ->color(fn (PartyStatus $state) => $state === PartyStatus::Active ? 'success' : 'gray'),
                TextColumn::make('created_at')->date()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('type')->options(collect(CustomerType::cases())->mapWithKeys(fn ($c) => [$c->value => $c->label()])),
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
        return [
            ContactsRelationManager::class,
            TravellersRelationManager::class,
            DocumentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'view' => ViewCustomer::route('/{record}'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }
}
