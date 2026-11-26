<?php

namespace App\Filament\App\Resources\FiscalYears\Pages;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\FiscalYear;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Filament\App\Resources\FiscalYears\FiscalYearResource;
use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;

/** @property FiscalYear $record */
class ViewFiscalYear extends ViewRecord
{
    protected static string $resource = FiscalYearResource::class;

    protected function getHeaderActions(): array
    {
        $svc = fn () => app(JournalVoucherService::class);
        $can = fn () => auth()->user()->can('accounting.periods') && ! $this->record->isClosed();

        return [
            Action::make('openingBalances')->label('Opening balances')->icon('heroicon-o-scale')
                ->visible($can)
                ->modalWidth('5xl')
                ->modalDescription(__('Enter each balance at the first day of the year. Any difference is posted to Opening balance equity.'))
                ->schema([
                    Repeater::make('lines')->hiddenLabel()->minItems(1)->defaultItems(3)->columns(12)->schema([
                        Select::make('account_id')->label('Account')->required()->searchable()->options(fn () => JournalEntryResource::accountOptions())->columnSpan(5),
                        TextInput::make('debit')->numeric()->minValue(0)->step('0.001')->columnSpan(2),
                        TextInput::make('credit')->numeric()->minValue(0)->step('0.001')->columnSpan(2),
                        Select::make('party')->label('Customer / supplier')->searchable()->columnSpan(3)
                            ->getSearchResultsUsing(fn (string $search) => JournalEntryResource::partySearch($search))
                            ->getOptionLabelUsing(fn ($value) => JournalEntryResource::partyLabel($value)),
                    ]),
                ])
                ->action(function (array $data) use ($svc) {
                    try {
                        $e = $svc()->postOpeningBalances($this->record, array_values($data['lines']));
                        Notification::make()->success()->title("Opening balances posted ({$e->number})")->send();
                    } catch (PostingRejected|AuthorizationException $e) {
                        Notification::make()->danger()->title(__('Not posted'))->body(__($e->getMessage()))->send();
                    }
                }),

            Action::make('closeYear')->label('Close year')->icon('heroicon-o-lock-closed')->color('danger')
                ->visible($can)
                ->requiresConfirmation()
                ->modalDescription("Transfers this year's income and expenses to Retained earnings and closes every period. Closed years cannot be reopened.")
                ->action(function () use ($svc) {
                    try {
                        $e = $svc()->closeYear($this->record);
                        Notification::make()->success()->title('Year closed'.($e ? " ({$e->number})" : ''))->send();
                        $this->record->refresh();
                    } catch (PostingRejected|AuthorizationException $e) {
                        Notification::make()->danger()->title(__('Not closed'))->body(__($e->getMessage()))->send();
                    }
                }),
        ];
    }
}
