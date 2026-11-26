<?php

namespace App\Filament\App\Resources\JournalEntries\Pages;

use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalVoucherService;
use App\Filament\App\Resources\JournalEntries\JournalEntryResource;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Auth\Access\AuthorizationException;

/** @property JournalEntry $record */
class ViewJournalEntry extends ViewRecord
{
    protected static string $resource = JournalEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reverse')->icon('heroicon-o-arrow-uturn-left')->color('danger')
                ->visible(fn () => auth()->user()->can('accounting.reverse') && ! $this->record->isReversed() && ! $this->record->reversal_of_id)
                ->requiresConfirmation()
                ->modalDescription(__('Posts an equal and opposite entry. The original stays in the books for the audit trail.'))
                ->schema([
                    DatePicker::make('date')->required()->default(now()),
                    Textarea::make('reason')->required()->maxLength(255),
                ])
                ->action(function (array $data) {
                    try {
                        $r = app(JournalVoucherService::class)->reverse($this->record, $data['date'], $data['reason']);
                        Notification::make()->success()->title("Reversed by {$r->number}")->send();
                        $this->redirect(JournalEntryResource::getUrl('view', ['record' => $r]));
                    } catch (PostingRejected|AuthorizationException $e) {
                        Notification::make()->danger()->title(__('Not reversed'))->body(__($e->getMessage()))->send();
                    }
                }),
        ];
    }
}
