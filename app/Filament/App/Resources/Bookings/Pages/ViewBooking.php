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
            EditAction::make(),
            Action::make('delete')->color('danger')->icon('heroicon-o-trash')
                ->visible(fn () => Gate::allows('delete', $this->record))
                ->requiresConfirmation()
                ->modalDescription('Only bookings without tickets can be deleted.')
                ->action(function () {
                    try {
                        app(BookingService::class)->delete($this->record);
                        Notification::make()->success()->title('Booking deleted')->send();
                        $this->redirect(BookingResource::getUrl('index'));
                    } catch (BookingRuleViolation $e) {
                        Notification::make()->danger()->title('Cannot delete')->body($e->getMessage())->send();
                    }
                }),
        ];
    }
}
