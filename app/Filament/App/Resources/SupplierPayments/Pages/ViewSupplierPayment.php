<?php

namespace App\Filament\App\Resources\SupplierPayments\Pages;

use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Payables\Models\SupplierPayment;
use App\Domain\Payables\Services\PayablesService;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use App\Filament\App\Resources\SupplierPayments\SupplierPaymentResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property SupplierPayment $record */
class ViewSupplierPayment extends ViewRecord
{
    protected static string $resource = SupplierPaymentResource::class;

    protected function resolveRecord(int|string $key): \Illuminate\Database\Eloquent\Model
    {
        return parent::resolveRecord($key)->load(['supplier', 'account', 'allocations.bill', 'journalEntry', 'creator']);
    }

    private function done(string $title): void
    {
        Notification::make()->success()->title($title)->send();
        $this->record = $this->resolveRecord($this->record->getKey());
    }

    protected function getHeaderActions(): array
    {
        $svc = fn () => app(PayablesService::class);

        return [
            Action::make('allocate')->label('Apply to bill')->icon('heroicon-o-link')
                ->visible(fn () => ! $this->record->isVoid() && (float) $this->record->unallocated() > 0 && auth()->user()->can('suppliers.payments'))
                ->schema([
                    Select::make('bill_id')->label('Bill')->required()->options(fn () => $svc()->openBills($this->record->supplier_id, $this->record->currency)),
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->default(fn () => $this->record->unallocated()),
                ])
                ->action(function (array $data) use ($svc) {
                    SupplierBillResource::attempt(fn () => $svc()->allocateExisting($this->record, SupplierBill::findOrFail($data['bill_id']), (string) $data['amount']), 'Not applied');
                    $this->done('Applied');
                }),

            Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn () => ! $this->record->isVoid() && auth()->user()->can('suppliers.payments'))
                ->requiresConfirmation()->modalDescription(__('Posts a reversal entry. Bills it settled become unpaid again.'))
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) use ($svc) {
                    SupplierBillResource::attempt(fn () => $svc()->voidPayment($this->record, $data['reason']), 'Not voided');
                    $this->done('Payment voided');
                }),
        ];
    }
}
