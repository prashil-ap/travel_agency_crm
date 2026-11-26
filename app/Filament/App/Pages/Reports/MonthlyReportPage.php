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

class MonthlyReportPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    use ExportsReportTable;

    protected string $view = 'filament.app.pages.report';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 24;

    protected static ?string $title = 'Monthly income and expense';

    protected static ?string $slug = 'reports/monthly';
    public function mount(): void
    {
        $this->form->fill(['year' => (int) now()->year]);
    }

    public function form(Schema $schema): Schema
    {
        $years = range((int) now()->year, (int) now()->year - 6);

        return $schema->statePath('data')->components([Grid::make(4)->schema([
            Select::make('year')->options(array_combine($years, $years))->required()->selectablePlaceholder(false),
        ])]);
    }

    public function reportTable(): array
    {
        $year = (int) ($this->data['year'] ?? now()->year);
        $m = app(FinancialStatements::class)->monthly($year);
        $rows = array_map(fn ($r) => ['cells' => [$r['label'], $r['income'], $r['cost_of_sales'], $r['expenses'], $r['profit']]], $m['months']);
        $t = $m['totals'];
        $rows[] = ['cells' => ["Total {$year}", $t['income'], $t['cost_of_sales'], $t['expenses'], $t['profit']], 'style' => 'total'];

        return [
            'title' => 'Monthly income and expense',
            'subtitle' => "January – December {$year}. Posted entries only; year-end closing excluded.",
            'columns' => [['label' => 'Month'], ['label' => 'Income', 'numeric' => true], ['label' => 'Cost of sales', 'numeric' => true], ['label' => 'Expenses', 'numeric' => true], ['label' => 'Profit', 'numeric' => true]],
            'rows' => $rows,
        ];
    }
}
