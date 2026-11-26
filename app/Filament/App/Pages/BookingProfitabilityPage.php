<?php

namespace App\Filament\App\Pages;

use App\Domain\Flights\Services\BookingProfitability;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Revenue, cost, profit and un-invoiced value per flight booking for a period (base currency). */
class BookingProfitabilityPage extends Page
{
    use \App\Filament\Shared\TranslatesPageLabels;

    protected string $view = 'filament.app.pages.booking-profitability';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartLine;

    protected static string|UnitEnum|null $navigationGroup = 'Travel operations';

    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Booking profitability';

    protected static ?string $slug = 'bookings/profitability';

    public ?array $data = [];

    public ?array $report = null;

    public static function canAccess(): bool
    {
        $u = auth()->user();

        return $u && app(ModuleAccess::class)->enabled(Module::Flights)
            && ($u->can('accounting.reports') || $u->can('reports.advanced') || $u->can('accounting.view'));
    }

    public function mount(): void
    {
        $this->form->fill(['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()]);
        $this->run();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Grid::make(3)->schema([
                DatePicker::make('from')->label('Bookings from')->required(),
                DatePicker::make('to')->required()->afterOrEqual('from'),
            ]),
        ]);
    }

    public function run(): void
    {
        $d = $this->form->getState();
        $this->report = app(BookingProfitability::class)->report($d['from'], $d['to']) + $d;
    }
}
