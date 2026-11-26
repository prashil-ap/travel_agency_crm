<?php

namespace App\Filament\App\Resources\Bookings\Pages;

use App\Domain\Flights\Exceptions\BookingRuleViolation;
use App\Domain\Flights\Services\BookingService;
use App\Filament\App\Resources\Bookings\BookingResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Gate;

class ViewBooking extends ViewRecord
{
    protected static string $resource = BookingResource::class;

    public function getTitle(): string
    {
        return "Booking {$this->record->reference}".($this->record->pnr ? " · PNR {$this->record->pnr}" : '');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('post')->label('Post tickets to accounts')->icon('heroicon-o-book-open')->color('success')
                ->visible(fn () => auth()->user()->can('accounting.journal')
                    && app(\App\Domain\Flights\Services\TicketPostingService::class)->enabled()
                    && $this->record->tickets()->whereNull('financially_posted_at')->where('status', '!=', 'void')->exists())
                ->requiresConfirmation()
                ->modalDescription(__('Posts ticket purchase costs (and supplier charges/refunds) to the supplier\'s payable account. Posted tickets can no longer be edited; corrections go through cancellation, refund or reissue. Customer amounts are posted when you invoice.'))
                ->action(function () {
                    try {
                        $n = app(\App\Domain\Flights\Services\TicketPostingService::class)->postBooking($this->record);
                        Notification::make()->success()->title("{$n} ticket(s) posted")->send();
                        $this->record = $this->record->fresh();
                    } catch (\App\Domain\Accounting\Exceptions\PostingRejected|\Illuminate\Auth\Access\AuthorizationException $e) {
                        Notification::make()->danger()->title(__('Not posted'))->body(__($e->getMessage()))->send();
                    }
                }),
            EditAction::make(),
            Action::make('delete')->color('danger')->icon('heroicon-o-trash')
                ->visible(fn () => Gate::allows('delete', $this->record))
                ->requiresConfirmation()
                ->modalDescription(__('Only bookings without tickets can be deleted.'))
                ->action(function () {
                    try {
                        app(BookingService::class)->delete($this->record);
                        Notification::make()->success()->title(__('Booking deleted'))->send();
                        $this->redirect(BookingResource::getUrl('index'));
                    } catch (BookingRuleViolation $e) {
                        Notification::make()->danger()->title(__('Cannot delete'))->body(__($e->getMessage()))->send();
                    }
                }),
        ];
    }
}
