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

class DailyReportPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    use ExportsReportTable;

    protected string $view = 'filament.app.pages.report';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 23;

    protected static ?string $title = 'Daily income and expense';

    protected static ?string $slug = 'reports/daily';
    public function mount(): void
    {
        $this->form->fill(['date' => now()->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([Grid::make(4)->schema([DatePicker::make('date')->required()->maxDate(now())])]);
    }

    public function reportTable(): array
    {
        $date = $this->data['date'] ?? now()->toDateString();
        $d = app(FinancialStatements::class)->daily($date);
        $p = $d['pnl'];
        $rows = [['cells' => ['Income', '', '', '', ''], 'style' => 'heading']];
        foreach ($p['income'] as $l) {
            $rows[] = ['cells' => [$l['name'], $l['code'], '', '', $l['amount']]];
        }
        $rows[] = ['cells' => ['Total income', '', '', '', $p['total_income']], 'style' => 'subtotal'];
        $rows[] = ['cells' => ['Costs and expenses', '', '', '', ''], 'style' => 'heading'];
        foreach ([...$p['cost_of_sales'], ...$p['expenses']] as $l) {
            $rows[] = ['cells' => [$l['name'], $l['code'], '', '', $l['amount']]];
        }
        $rows[] = ['cells' => ['Total costs and expenses', '', '', '', bcadd($p['total_cost_of_sales'], $p['total_expenses'], 3)], 'style' => 'subtotal'];
        $rows[] = ['cells' => ['Net for the day', '', '', '', $p['net_profit']], 'style' => 'total'];
        $rows[] = ['cells' => ['Cash and bank (opening · in · out → closing)', '', '', '', ''], 'style' => 'heading'];
        foreach ($d['cash'] as $c) {
            $rows[] = ['cells' => [$c['name'], $c['opening'], $c['in'], $c['out'], $c['closing']]];
        }
        $rows[] = ['cells' => ['Total cash movement', '', $d['cash_in'], $d['cash_out'], bcsub($d['cash_in'], $d['cash_out'], 3)], 'style' => 'subtotal'];

        return [
            'title' => 'Daily income and expense',
            'subtitle' => Carbon::parse($date)->format('l, d M Y').'. Posted entries only.',
            'columns' => [['label' => 'Item'], ['label' => 'Code / opening', 'numeric' => true], ['label' => 'In', 'numeric' => true], ['label' => 'Out', 'numeric' => true], ['label' => 'Amount / closing', 'numeric' => true]],
            'rows' => $rows,
        ];
    }
}
