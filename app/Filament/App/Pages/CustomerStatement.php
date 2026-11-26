<?php

namespace App\Filament\App\Pages;

use App\Domain\Billing\Services\BillingService;
use App\Domain\MasterData\Models\Currency;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Models\Customer;
use App\Domain\Tenancy\TenantContext;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Customer account statement (opening balance, documents, receipts, running balance). */
class CustomerStatement extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.customer-statement';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Sales & billing';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Customer statement';

    protected static ?string $slug = 'billing/statement';

    public ?array $data = [];

    public ?array $statement = null;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Invoicing) && (bool) auth()->user()?->can('invoices.view');
    }

    public function mount(): void
    {
        $this->form->fill([
            'customer_id' => request()->integer('customer') ?: null,
            'currency' => app(TenantContext::class)->getOrFail()->base_currency,
            'from' => now()->startOfMonth()->toDateString(),
            'to' => now()->toDateString(),
        ]);
        if ($this->data['customer_id']) {
            $this->run();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(4)->schema([
                Select::make('customer_id')->label('Customer')->required()->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Customer::where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                        ->limit(20)->get()->mapWithKeys(fn ($c) => [$c->id => "{$c->name} ({$c->code})"]))
                    ->getOptionLabelUsing(fn ($value) => ($c = Customer::withTrashed()->find($value)) ? "{$c->name} ({$c->code})" : null),
                Select::make('currency')->options(fn () => Currency::options())->required()->searchable(),
                DatePicker::make('from')->required(),
                DatePicker::make('to')->required()->afterOrEqual('from'),
            ]),
        ]);
    }

    public function run(): void
    {
        $d = $this->form->getState();
        $customer = Customer::withTrashed()->findOrFail($d['customer_id']);
        $this->statement = app(BillingService::class)->statement($customer, $d['currency'], $d['from'], $d['to'])
            + ['customer' => "{$customer->name} ({$customer->code})", 'currency' => $d['currency'], 'from' => $d['from'], 'to' => $d['to']];
    }
}
