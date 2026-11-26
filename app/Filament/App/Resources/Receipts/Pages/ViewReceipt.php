<?php

namespace App\Filament\App\Resources\Receipts\Pages;

use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\DocumentPdf;
use App\Filament\App\Resources\Receipts\ReceiptResource;
use App\Filament\App\Support\Billing\BillingPages;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property Receipt $record */
class ViewReceipt extends ViewRecord
{
    protected static string $resource = ReceiptResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pdf')->label('PDF')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn () => response()->streamDownload(fn () => print(app(DocumentPdf::class)->forReceipt($this->record)), $this->record->number.'.pdf', ['Content-Type' => 'application/pdf'])),

            Action::make('allocate')->label('Apply to invoice')->icon('heroicon-o-link')
                ->visible(fn () => ! $this->record->isVoid() && (float) $this->record->unallocated() > 0 && auth()->user()->can('receipts.create'))
                ->schema([
                    Select::make('document_id')->label('Invoice / debit note')->required()
                        ->options(fn () => ReceiptResource::openDocuments($this->record->customer_id, $this->record->currency)),
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->default(fn () => $this->record->unallocated()),
                ])
                ->action(function (array $data) {
                    BillingPages::attempt(fn () => app(BillingService::class)->allocateExisting($this->record, SalesDocument::findOrFail($data['document_id']), $data['amount']));
                    Notification::make()->success()->title(__('Applied'))->send();
                    $this->record->refresh();
                }),

            Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                ->visible(fn () => ! $this->record->isVoid() && auth()->user()->can('invoices.void'))
                ->requiresConfirmation()
                ->modalDescription(__('Use for bounced cheques or entry mistakes. Invoices it paid become unpaid again.'))
                ->schema([Textarea::make('reason')->required()->maxLength(255)])
                ->action(function (array $data) {
                    BillingPages::attempt(fn () => app(BillingService::class)->voidReceipt($this->record, $data['reason']));
                    Notification::make()->success()->title(__('Receipt voided'))->send();
                    $this->record->refresh();
                }),
        ];
    }
}
