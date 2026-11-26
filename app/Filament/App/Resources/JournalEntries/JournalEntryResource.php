<?php

namespace App\Filament\App\Resources\JournalEntries;

use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Modules\Concerns\RequiresModule;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Filament\App\Resources\JournalEntries\Pages;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class JournalEntryResource extends Resource
{
    use \App\Filament\Shared\TranslatesResourceLabels;

    use RequiresModule;

    protected static ?string $model = JournalEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Journal vouchers';

    protected static ?string $modelLabel = 'journal voucher';

    protected static ?string $slug = 'accounting/journals';

    protected static ?string $recordTitleAttribute = 'number';

    public static function requiredModule(): Module
    {
        return Module::Accounting;
    }

    public static function canCreate(): bool
    {
        return (bool) auth()->user()?->can('accounting.journal');
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    /** Postable accounts as options. */
    public static function accountOptions(): array
    {
        return Account::where('is_group', false)->where('is_active', true)->orderBy('code')->get()
            ->mapWithKeys(fn ($a) => [$a->id => $a->label()])->all();
    }

    public static function partySearch(string $search): array
    {
        $c = Customer::where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->limit(10)->get()
            ->mapWithKeys(fn ($x) => ["customer:{$x->id}" => "Customer · {$x->name} ({$x->code})"]);
        $s = Supplier::where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%")->limit(10)->get()
            ->mapWithKeys(fn ($x) => ["supplier:{$x->id}" => "Supplier · {$x->name} ({$x->code})"]);

        return $c->merge($s)->all();
    }

    public static function partyLabel(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        [$kind, $id] = array_pad(explode(':', $value, 2), 2, null);
        $party = match ($kind) {
            'customer' => Customer::withTrashed()->find($id),
            'supplier' => Supplier::withTrashed()->find($id),
            default => null,
        };

        return $party ? ucfirst($kind)." · {$party->name} ({$party->code})" : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['lines.account', 'period', 'poster', 'reversalOf', 'reversedBy']);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Journal voucher')->columns(3)->schema([
                DatePicker::make('entry_date')->label('Date')->required()->default(now()),
                TextInput::make('narration')->required()->maxLength(500)->columnSpan(2),
            ]),
            Section::make('Lines')->description(__('Debits must equal credits. Tag receivable/payable lines with the customer or supplier.'))->schema([
                Repeater::make('lines')->hiddenLabel()->minItems(2)->defaultItems(2)->columns(12)->reorderable()
                    ->schema([
                        Select::make('account_id')->label('Account')->required()->searchable()->options(fn () => static::accountOptions())->columnSpan(4),
                        TextInput::make('debit')->numeric()->minValue(0)->step('0.001')->columnSpan(2),
                        TextInput::make('credit')->numeric()->minValue(0)->step('0.001')->columnSpan(2),
                        Select::make('party')->label('Customer / supplier')->searchable()->columnSpan(2)
                            ->getSearchResultsUsing(fn (string $search) => static::partySearch($search))
                            ->getOptionLabelUsing(fn ($value) => static::partyLabel($value)),
                        TextInput::make('description')->maxLength(500)->columnSpan(2),
                    ]),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make()->columnSpanFull()->columns(4)->schema([
                TextEntry::make('number')->weight('bold'),
                TextEntry::make('voucher_type')->badge()->formatStateUsing(fn (VoucherType $state) => $state->label()),
                TextEntry::make('entry_date')->date(),
                TextEntry::make('period.name')->label('Period'),
                TextEntry::make('narration')->columnSpan(2),
                TextEntry::make('total')->label('Total'),
                TextEntry::make('poster.name')->label('Posted by')->placeholder(__('System')),
                TextEntry::make('source_label')->label('Source')->placeholder('-')
                    ->state(fn (JournalEntry $record) => $record->source_type ? class_basename($record->source_type).' #'.$record->source_id : null),
                TextEntry::make('reversalOf.number')->label('Reverses')->placeholder('-'),
                TextEntry::make('reversedBy.number')->label('Reversed by')->placeholder('-')->color('danger'),
            ]),
            Section::make('Lines')->columnSpanFull()->schema([
                RepeatableEntry::make('lines')->hiddenLabel()->columns(6)->schema([
                    TextEntry::make('account.code')->label('Code'),
                    TextEntry::make('account.name')->label('Account')->columnSpan(2),
                    TextEntry::make('debit')->formatStateUsing(fn ($state) => (float) $state ? $state : ''),
                    TextEntry::make('credit')->formatStateUsing(fn ($state) => (float) $state ? $state : ''),
                    TextEntry::make('description')->placeholder('-'),
                ]),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('poster'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->searchable()->sortable()->weight('bold'),
                TextColumn::make('entry_date')->date()->sortable(),
                TextColumn::make('voucher_type')->label('Type')->badge()->formatStateUsing(fn (VoucherType $state) => $state->label()),
                TextColumn::make('narration')->searchable()->limit(50),
                TextColumn::make('total')->alignEnd(),
                TextColumn::make('reversed_by_id')->label('')->formatStateUsing(fn ($state) => $state ? 'Reversed' : null)->badge()->color('danger'),
                TextColumn::make('poster.name')->label('Posted by')->placeholder(__('System'))->toggleable(),
            ])
            ->filters([
                SelectFilter::make('voucher_type')->label('Type')->options(collect(VoucherType::cases())->mapWithKeys(fn ($t) => [$t->value => $t->label()])),
                Filter::make('entry_date')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('entry_date', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('entry_date', '<=', $d))),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListJournalEntries::route('/'),
            'create' => Pages\CreateJournalEntry::route('/create'),
            'view' => Pages\ViewJournalEntry::route('/{record}'),
        ];
    }
}
