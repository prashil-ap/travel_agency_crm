<?php

namespace App\Filament\App\Pages;

use App\Domain\Accounting\Services\LedgerService;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class TrialBalancePage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.trial-balance';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|UnitEnum|null $navigationGroup = 'Accounting';

    protected static ?int $navigationSort = 20;

    protected static ?string $title = 'Trial balance';

    protected static ?string $slug = 'accounting/trial-balance';

    public ?array $data = [];

    public ?array $report = null;

    public static function canAccess(): bool
    {
        return app(ModuleAccess::class)->enabled(Module::Accounting) && (bool) auth()->user()?->can('accounting.view');
    }

    public function mount(): void
    {
        $this->form->fill(['as_at' => now()->toDateString()]);
        $this->run();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([Grid::make(4)->schema([DatePicker::make('as_at')->label('As at')->required()])]);
    }

    public function run(): void
    {
        $tb = app(LedgerService::class)->trialBalance($this->form->getState()['as_at']);
        $this->report = [
            'rows' => array_map(fn ($r) => ['code' => $r['account']->code, 'name' => $r['account']->name, 'type' => $r['account']->type->label(),
                'debit' => $r['debit'], 'credit' => $r['credit'], 'id' => $r['account']->id], $tb['rows']),
            'debit_total' => $tb['debit_total'], 'credit_total' => $tb['credit_total'],
        ];
    }

    protected function getHeaderActions(): array
    {
        return \App\Filament\App\Pages\Reports\ReportActions::make(fn () => $this->reportTable());
    }

    /** Export table for the trial balance currently shown. */
    public function reportTable(): array
    {
        if (! $this->report) {
            $this->run();
        }
        $rows = array_map(fn ($r) => ['cells' => [$r['code'], $r['name'], $r['type'], (float) $r['debit'] ? $r['debit'] : '', (float) $r['credit'] ? $r['credit'] : '']], $this->report['rows']);
        $rows[] = ['cells' => ['', 'Total', '', $this->report['debit_total'], $this->report['credit_total']], 'style' => 'total'];

        return [
            'title' => 'Trial balance',
            'subtitle' => 'As at '.\Illuminate\Support\Carbon::parse($this->data['as_at'] ?? now())->format('d M Y').'. Posted entries only.',
            'columns' => [['label' => 'Code'], ['label' => 'Account'], ['label' => 'Type'], ['label' => 'Debit', 'numeric' => true], ['label' => 'Credit', 'numeric' => true]],
            'rows' => $rows,
        ];
    }
}
