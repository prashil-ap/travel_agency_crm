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

class BalanceSheetPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    use ExportsReportTable;

    protected string $view = 'filament.app.pages.report';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingLibrary;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 22;

    protected static ?string $title = 'Balance sheet';

    protected static ?string $slug = 'reports/balance-sheet';
    public function mount(): void
    {
        $this->form->fill(['as_at' => now()->toDateString()]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([Grid::make(4)->schema([DatePicker::make('as_at')->label('As at')->required()])]);
    }

    public function reportTable(): array
    {
        $asAt = $this->data['as_at'] ?? now()->toDateString();
        $b = app(FinancialStatements::class)->balanceSheet($asAt);
        $rows = [];
        $section = function (string $heading, array $lines, array $extra, string $totalLabel, string $total) use (&$rows, $asAt) {
            $rows[] = ['cells' => [$heading, '', ''], 'style' => 'heading'];
            foreach ($lines as $l) {
                $rows[] = ['cells' => [$l['name'], $l['code'], $l['amount']], 'url' => AccountLedgerPage::getUrl(['account' => $l['id'], 'to' => $asAt])];
            }
            foreach ($extra as $e) {
                $rows[] = ['cells' => $e];
            }
            $rows[] = ['cells' => [$totalLabel, '', $total], 'style' => 'subtotal'];
        };
        $section('Assets', $b['assets'], [], 'Total assets', $b['total_assets']);
        $section('Liabilities', $b['liabilities'], [], 'Total liabilities', $b['total_liabilities']);
        $section('Equity', $b['equity'], [['Current period earnings (not yet closed)', '', $b['current_earnings']]], 'Total equity', $b['total_equity']);
        $rows[] = ['cells' => ['Total liabilities and equity', '', bcadd($b['total_liabilities'], $b['total_equity'], 3)], 'style' => 'total'];

        return [
            'title' => 'Balance sheet',
            'subtitle' => 'As at '.Carbon::parse($asAt)->format('d M Y').'. Posted entries only.',
            'columns' => [['label' => 'Account'], ['label' => 'Code'], ['label' => 'Amount', 'numeric' => true]],
            'rows' => $rows,
            'notice' => $b['balanced']
                ? ['tone' => 'success', 'text' => 'Balanced: assets equal liabilities plus equity.']
                : ['tone' => 'danger', 'text' => "Out of balance by {$b['difference']}. Check the chart of accounts types."],
        ];
    }
}
