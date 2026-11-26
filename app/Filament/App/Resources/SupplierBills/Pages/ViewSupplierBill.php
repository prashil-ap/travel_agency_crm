<?php

namespace App\Filament\App\Resources\SupplierBills\Pages;

use App\Domain\Payables\Enums\BillStatus;
use App\Domain\Payables\Models\SupplierBill;
use App\Domain\Payables\Services\PayablesService;
use App\Filament\App\Resources\SupplierBills\SupplierBillResource;
use App\Filament\App\Resources\SupplierPayments\SupplierPaymentResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property SupplierBill $record */
class ViewSupplierBill extends ViewRecord
{
    protected static string $resource = SupplierBillResource::class;

    protected function resolveRecord(int|string $key): \Illuminate\Database\Eloquent\Model
    {
        return parent::resolveRecord($key)->load(['supplier', 'lines.account', 'allocations.payment', 'journalEntry', 'creator']);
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
            Action::make('post')->label('Post bill')->icon('heroicon-o-check')->color('success')
                ->visible(fn () => $this->record->status === BillStatus::Draft && auth()->user()->can('suppliers.bills'))
                ->requiresConfirmation()->modalDescription(__('Numbers the bill, adds it to the supplier\'s payable balance and posts it to the books.'))
                ->action(function () use ($svc) {
                    SupplierBillResource::attempt(fn () => $svc()->postBill($this->record), 'Not posted');
                    $this->done('Bill posted');
                }),

            Action::make('pay')->label('Pay')->icon('heroicon-o-banknotes')
                ->visible(fn () => $this->record->status->isOpen() && auth()->user()->can('suppliers.payments'))
                ->url(fn () => SupplierPaymentResource::getUrl('create', ['supplier' => $this->record->supplier_id, 'bill' => $this->record->id])),

            Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn () => $this->record->status->isOpen() && auth()->user()->can('suppliers.bills'))
                ->requiresConfirmation()->modalDescription(__('Posts a reversal entry. Only bills without payments can be voided.'))
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) use ($svc) {
                    SupplierBillResource::attempt(fn () => $svc()->voidBill($this->record, $data['reason']), 'Not voided');
                    $this->done('Bill voided');
                }),

            EditAction::make(),
            DeleteAction::make()->using(fn () => SupplierBillResource::attempt(fn () => $svc()->deleteDraft($this->record) ?? true, 'Not deleted')),
        ];
    }
}
