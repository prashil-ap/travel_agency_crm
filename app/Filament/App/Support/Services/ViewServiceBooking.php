<?php

namespace App\Filament\App\Support\Services;

use App\Domain\Modules\Module;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Enums\VisaStatus;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Services\ServiceBookingService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;

/** @property ServiceBooking $record */
abstract class ViewServiceBooking extends ViewRecord
{
    public function getTitle(): string
    {
        return "{$this->record->reference} · {$this->record->customer->name}";
    }

    private function can(string $action): bool
    {
        return (bool) auth()->user()?->can(static::getResource()::permission($action));
    }

    private function run(string $success, callable $callback): void
    {
        ServicePages::attempt($callback);
        Notification::make()->success()->title($success)->send();
        $this->record->refresh();
    }

    private static function charges(bool $refunds = false): array
    {
        return [
            Section::make($refunds ? 'Refund amounts' : 'Charges')->description(__('In the booking currency. Supplier and customer amounts are recorded separately.'))
                ->columns(2)->schema(array_values(array_filter([
                    $refunds ? TextInput::make('supplier_refund')->label('Refund from supplier')->numeric()->minValue(0)->step('0.001')->default('0') : null,
                    $refunds ? TextInput::make('customer_refund')->label('Refund to customer')->numeric()->minValue(0)->step('0.001')->default('0') : null,
                    TextInput::make('supplier_charge')->label('Supplier charge (we pay)')->numeric()->minValue(0)->step('0.001')->default('0'),
                    TextInput::make('customer_charge')->label('Customer charge (we collect)')->numeric()->minValue(0)->step('0.001')->default('0'),
                ]))),
            Textarea::make('reason')->required()->maxLength(255)->rows(2),
        ];
    }

    protected function getHeaderActions(): array
    {
        $svc = fn () => app(ServiceBookingService::class);
        $status = fn () => $this->record->status;

        return [
            EditAction::make()->visible(fn () => static::getResource()::canEdit($this->record)),

            Action::make('confirm')->label('Mark confirmed')->icon('heroicon-o-check')->color('info')
                ->visible(fn () => $this->can('update') && $status() === ServiceStatus::Pending)
                ->action(fn () => $this->run('Marked confirmed', fn () => $svc()->changeStatus($this->record, ServiceStatus::Confirmed))),
            Action::make('complete')->label('Mark completed')->icon('heroicon-o-check-badge')->color('success')
                ->visible(fn () => $this->can('update') && $status() === ServiceStatus::Confirmed)
                ->requiresConfirmation()
                ->action(fn () => $this->run('Marked completed', fn () => $svc()->changeStatus($this->record, ServiceStatus::Completed))),

            Action::make('visaStatus')->label('Update visa status')->icon('heroicon-o-identification')
                ->visible(fn () => $this->record->module === Module::Visas && $this->can('update'))
                ->schema([
                    Select::make('status')->required()->options(fn () => collect(VisaStatus::cases())
                        ->filter(fn (VisaStatus $s) => $this->record->visaApplication->application_status->canMoveTo($s))
                        ->mapWithKeys(fn ($s) => [$s->value => $s->label()])),
                    TextInput::make('government_reference')->maxLength(60),
                    DatePicker::make('valid_from'),
                    DatePicker::make('valid_until')->afterOrEqual('valid_from'),
                    Textarea::make('note')->maxLength(255),
                ])
                ->action(fn (array $data) => $this->run('Visa status updated', fn () => $svc()->updateVisaStatus(
                    $this->record, VisaStatus::from($data['status']), array_filter($data, fn ($v) => $v !== null && $v !== ''),
                ))),

            ActionGroup::make([
                Action::make('backToPending')->label('Back to pending')->icon('heroicon-o-arrow-uturn-left')
                    ->visible(fn () => $this->can('update') && $status() === ServiceStatus::Confirmed)
                    ->action(fn () => $this->run('Moved back to pending', fn () => $svc()->changeStatus($this->record, ServiceStatus::Pending))),
                Action::make('cancel')->icon('heroicon-o-x-circle')->color('warning')
                    ->visible(fn () => $this->can('cancel') && $status()->isOpen())
                    ->schema(self::charges())
                    ->action(fn (array $data) => $this->run('Booking cancelled', fn () => $svc()->cancel(
                        $this->record, $data['reason'], $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                    ))),
                Action::make('refund')->icon('heroicon-o-receipt-refund')->color('warning')
                    ->visible(fn () => $this->can('refund') && $status() !== ServiceStatus::Refunded)
                    ->schema(self::charges(refunds: true))
                    ->action(fn (array $data) => $this->run('Refund recorded', fn () => $svc()->refund(
                        $this->record, $data['reason'], $data['supplier_refund'] ?? '0', $data['customer_refund'] ?? '0', $data['supplier_charge'] ?? '0', $data['customer_charge'] ?? '0',
                    ))),
                Action::make('delete')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn () => $this->can('delete') && $status() === ServiceStatus::Pending && ! $this->record->isPosted())
                    ->requiresConfirmation()
                    ->action(function () use ($svc) {
                        ServicePages::attempt(fn () => $svc()->delete($this->record));
                        Notification::make()->success()->title(__('Deleted'))->send();
                        $this->redirect(static::getResource()::getUrl('index'));
                    }),
            ])->label('More')->button()->color('gray'),
        ];
    }
}
