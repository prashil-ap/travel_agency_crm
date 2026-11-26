<?php

namespace App\Filament\App\Resources\FiscalYears\Pages;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Services\PeriodService;
use App\Filament\App\Resources\FiscalYears\FiscalYearResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;

class ListFiscalYears extends ListRecords
{
    protected static string $resource = FiscalYearResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newYear')->label('New fiscal year')->icon('heroicon-o-plus')
                ->visible(fn () => auth()->user()->can('accounting.periods'))
                ->schema([DatePicker::make('start')->label('First day')->required()->helperText(__('Twelve monthly periods are created from this month.'))])
                ->action(function (array $data) {
                    try {
                        $year = app(PeriodService::class)->createYear(Carbon::parse($data['start']));
                        Notification::make()->success()->title("{$year->name} created")->send();
                    } catch (PostingRejected $e) {
                        Notification::make()->danger()->title(__('Not created'))->body(__($e->getMessage()))->send();
                    }
                }),
        ];
    }
}
