<?php

namespace App\Filament\App\Pages;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Services\AgeingService;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Customer receivables and supplier payables ageing (base currency). */
class CreditAgeingPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.credit-ageing';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Finance';

    protected static ?int $navigationSort = 30;

    protected static ?string $title = 'Credit ageing';

    protected static ?string $slug = 'credit/ageing';

    public ?array $data = [];

    public ?array $report = null;

    public static function canSeeCustomers(): bool
    {
        $u = auth()->user();

        return $u && ($u->can('credit.view') || $u->can('invoices.view') || $u->can('accounting.view'));
    }

    public static function canSeeSuppliers(): bool
    {
        $u = auth()->user();

        return $u && app(ModuleAccess::class)->enabled(Module::Suppliers)
            && ($u->can('suppliers.payments') || $u->can('suppliers.bills') || $u->can('accounting.view'));
    }

    public static function canAccess(): bool
    {
        return static::canSeeCustomers() || static::canSeeSuppliers();
    }

    public function mount(): void
    {
        $this->form->fill(['side' => static::canSeeCustomers() ? 'customers' : 'suppliers', 'as_at' => now()->toDateString()]);
        $this->run();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(3)->schema([
                Select::make('side')->label('Show')->required()->selectablePlaceholder(false)->options(array_filter([
                    'customers' => static::canSeeCustomers() ? 'Customer receivables' : null,
                    'suppliers' => static::canSeeSuppliers() ? 'Supplier payables' : null,
                ])),
                DatePicker::make('as_at')->label('As at')->required()->maxDate(now()),
            ]),
        ]);
    }

    public function run(): void
    {
        $d = $this->form->getState();
        $side = $d['side'] === 'suppliers' && static::canSeeSuppliers() ? 'suppliers' : 'customers';
        abort_unless($side === 'suppliers' || static::canSeeCustomers(), 403);
        $this->report = app(AgeingService::class)->{$side}($d['as_at']) + ['side' => $side, 'as_at' => $d['as_at']];
    }
}
