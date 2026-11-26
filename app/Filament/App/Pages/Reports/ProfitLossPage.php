<?php

namespace App\Filament\App\Pages\Reports;

use App\Domain\Accounting\Services\FinancialStatements;
use App\Filament\App\Pages\AccountLedgerPage;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use UnitEnum;

class ProfitLossPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    use ExportsReportTable;

    protected string $view = 'filament.app.pages.report';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 21;

    protected static ?string $title = 'Profit and loss';

    protected static ?string $slug = 'reports/profit-and-loss';
    public function mount(): void
    {
        $this->form->fill(['from' => now()->startOfYear()->toDateString(), 'to' => now()->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([Grid::make(4)->schema([
            DatePicker::make('from')->required(), DatePicker::make('to')->required()->afterOrEqual('from'),
        ])]);
    }

    public function reportTable(): array
    {
        $from = $this->data['from'] ?? now()->startOfYear()->toDateString();
        $to = $this->data['to'] ?? now()->toDateString();
        $p = app(FinancialStatements::class)->profitAndLoss($from, $to);
        $rows = [];
        $section = function (string $heading, array $lines, string $totalLabel, string $total) use (&$rows, $from, $to) {
            $rows[] = ['cells' => [$heading, '', ''], 'style' => 'heading'];
            foreach ($lines as $l) {
                $rows[] = ['cells' => [$l['name'], $l['code'], $l['amount']], 'url' => AccountLedgerPage::getUrl(['account' => $l['id'], 'from' => $from, 'to' => $to])];
            }
            $rows[] = ['cells' => [$totalLabel, '', $total], 'style' => 'subtotal'];
        };
        $section('Income', $p['income'], 'Total income', $p['total_income']);
        $section('Cost of sales', $p['cost_of_sales'], 'Total cost of sales', $p['total_cost_of_sales']);
        $rows[] = ['cells' => ['Gross profit', '', $p['gross_profit']], 'style' => 'total'];
        $section('Expenses', $p['expenses'], 'Total expenses', $p['total_expenses']);
        $rows[] = ['cells' => [str_starts_with($p['net_profit'], '-') ? 'Net loss' : 'Net profit', '', $p['net_profit']], 'style' => 'total'];

        return [
            'title' => 'Profit and loss',
            'subtitle' => Carbon::parse($from)->format('d M Y').' – '.Carbon::parse($to)->format('d M Y').'. Posted entries only; year-end closing excluded.',
            'columns' => [['label' => 'Account'], ['label' => 'Code'], ['label' => 'Amount', 'numeric' => true]],
            'rows' => $rows,
        ];
    }
}
