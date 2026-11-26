<?php

namespace App\Filament\App\Support\Billing;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Enums\ReceiptMethod;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\DocumentPdf;
use App\Filament\App\Resources\Invoices\InvoiceResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

/** @property SalesDocument $record */
abstract class ViewSalesDocument extends ViewRecord
{
    public function getTitle(): string
    {
        return $this->record->type->label().' '.$this->record->displayNumber();
    }

    private function can(string $p): bool
    {
        return (bool) auth()->user()?->can($p);
    }

    /** "Credit: limit 500.000 · available 120.000" for the issue confirmation. */
    protected static function creditLine(SalesDocument $doc): string
    {
        $s = app(\App\Domain\Parties\Services\CustomerCreditService::class)->summary($doc->customer);
        if ($s['status'] !== \App\Domain\Parties\Enums\CreditStatus::Active) {
            return 'Account is '.str_replace('_', ' ', $s['status']->value).'.';
        }

        return $s['enabled']
            ? "Customer credit: limit {$s['limit']}, currently owed {$s['exposure']}, available {$s['available']}."
            : "Customer owes {$s['exposure']} (no credit limit set).";
    }

    private function done(string $title): void
    {
        Notification::make()->success()->title($title)->send();
        $this->record->refresh();
    }

    protected function getHeaderActions(): array
    {
        $svc = fn () => app(BillingService::class);
        $doc = fn () => $this->record;
        $type = $this->record->type;
        $open = fn () => in_array($doc()->status, [DocumentStatus::Issued, DocumentStatus::PartiallyPaid], true);

        return [
            EditAction::make()->visible(fn () => static::getResource()::canEdit($doc())),

            Action::make('issue')->label($type === DocumentType::Quotation ? 'Send (number & lock)' : 'Issue')
                ->icon('heroicon-o-paper-airplane')->color('success')
                ->visible(fn () => $doc()->isDraft() && static::getResource()::canCreate())
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Issuing assigns the next number and locks the document. Corrections afterwards need a credit/debit note or void.'
                    .($doc()->type->isReceivable() ? ' '.static::creditLine($doc()) : ''))
                ->schema(fn () => $doc()->type->isReceivable() && $this->can('credit.override_limit') ? [
                    Textarea::make('credit_override')->label('Credit override reason')->rows(2)->maxLength(255)
                        ->helperText(__('Only needed if this invoice exceeds the customer\'s credit limit or the account is on hold. Overrides are audited.')),
                ] : [])
                ->action(function (array $data) use ($svc, $doc) {
                    BillingPages::attempt(fn () => $svc()->issue($doc(), $data['credit_override'] ?? null));
                    $this->done('Issued as '.$doc()->fresh()->number);
                }),

            Action::make('pdf')->label('PDF')->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->action(fn () => response()->streamDownload(fn () => print(app(DocumentPdf::class)->forDocument($doc())), $doc()->displayNumber().'.pdf', ['Content-Type' => 'application/pdf'])),

            Action::make('recordPayment')->label('Record payment')->icon('heroicon-o-banknotes')->color('success')
                ->visible(fn () => $type->isReceivable() && $open() && $this->can('receipts.create'))
                ->fillForm(fn () => ['amount' => $doc()->outstanding(), 'receipt_date' => now()->toDateString()])
                ->schema([
                    TextInput::make('amount')->required()->numeric()->minValue(0.001)->step('0.001')->prefix(fn () => $doc()->currency)
                        ->helperText(fn () => 'Outstanding: '.$doc()->currency.' '.$doc()->outstanding().'. A smaller amount records a partial payment.'),
                    DatePicker::make('receipt_date')->required()->maxDate(now()),
                    Select::make('method')->options(collect(ReceiptMethod::cases())->mapWithKeys(fn ($m) => [$m->value => $m->label()]))->required(),
                    TextInput::make('reference')->maxLength(60)->helperText(__('Required for cheques and bank transfers')),
                    Textarea::make('notes')->rows(2),
                ])
                ->action(function (array $data) use ($svc, $doc) {
                    $r = BillingPages::attempt(fn () => $svc()->recordReceipt(
                        ['customer_id' => $doc()->customer_id, 'currency' => $doc()->currency] + $data,
                        // Settle up to the outstanding amount; any excess stays on account as an advance.
                        [['document_id' => $doc()->id, 'amount' => \App\Domain\Shared\Money\Money::compare($data['amount'], $doc()->outstanding()) > 0 ? $doc()->outstanding() : (string) $data['amount']]],
                    ));
                    $this->done("Receipt {$r->number} recorded");
                }),

            ActionGroup::make([
                Action::make('accept')->icon('heroicon-o-hand-thumb-up')
                    ->visible(fn () => $type === DocumentType::Quotation && $doc()->status === DocumentStatus::Sent && $this->can('invoices.update'))
                    ->action(function () use ($svc, $doc) {
                        BillingPages::attempt(fn () => $svc()->markQuotation($doc(), DocumentStatus::Accepted));
                        $this->done('Marked accepted');
                    }),
                Action::make('decline')->icon('heroicon-o-hand-thumb-down')
                    ->visible(fn () => $type === DocumentType::Quotation && in_array($doc()->status, [DocumentStatus::Sent, DocumentStatus::Accepted], true) && $this->can('invoices.update'))
                    ->requiresConfirmation()
                    ->action(function () use ($svc, $doc) {
                        BillingPages::attempt(fn () => $svc()->markQuotation($doc(), DocumentStatus::Declined));
                        $this->done('Marked declined');
                    }),
                Action::make('convert')->label('Convert to invoice')->icon('heroicon-o-document-duplicate')
                    ->visible(fn () => $type === DocumentType::Quotation && in_array($doc()->status, [DocumentStatus::Sent, DocumentStatus::Accepted], true) && $this->can('invoices.create'))
                    ->requiresConfirmation()
                    ->action(function () use ($svc, $doc) {
                        $invoice = BillingPages::attempt(fn () => $svc()->convertQuotation($doc()));
                        Notification::make()->success()->title(__('Draft invoice created'))->send();
                        $this->redirect(InvoiceResource::getUrl('edit', ['record' => $invoice]));
                    }),
                Action::make('creditNote')->label('Issue credit note')->icon('heroicon-o-receipt-refund')
                    ->visible(fn () => $type->isReceivable() && $doc()->status->isFinal() && $this->can('invoices.credit_notes'))
                    ->modalWidth('5xl')
                    ->schema([SalesDocumentResource::lineRepeater(), Textarea::make('notes')->label('Reason')->required()->rows(2)])
                    ->action(function (array $data) use ($svc, $doc) {
                        $cn = BillingPages::attempt(fn () => $svc()->issue($svc()->createDraft(DocumentType::CreditNote, [
                            'customer_id' => $doc()->customer_id, 'currency' => $doc()->currency, 'related_document_id' => $doc()->id, 'notes' => $data['notes'],
                        ], $data['lines'])));
                        $this->done("Credit note {$cn->number} issued");
                    }),
                Action::make('debitNote')->label('Issue debit note')->icon('heroicon-o-plus-circle')
                    ->visible(fn () => $type === DocumentType::Invoice && $doc()->status->isFinal() && $this->can('invoices.create'))
                    ->modalWidth('5xl')
                    ->schema([SalesDocumentResource::lineRepeater(), Textarea::make('notes')->label('Reason')->required()->rows(2)])
                    ->action(function (array $data) use ($svc, $doc) {
                        $dn = BillingPages::attempt(fn () => $svc()->issue($svc()->createDraft(DocumentType::DebitNote, [
                            'customer_id' => $doc()->customer_id, 'currency' => $doc()->currency, 'related_document_id' => $doc()->id, 'notes' => $data['notes'],
                        ], $data['lines'])));
                        $this->done("Debit note {$dn->number} issued");
                    }),
                Action::make('void')->icon('heroicon-o-no-symbol')->color('danger')
                    ->visible(fn () => $doc()->status->isFinal() && $type !== DocumentType::Quotation && $this->can('invoices.void'))
                    ->requiresConfirmation()
                    ->modalDescription(__('Only possible when no payments or credits are allocated and the document is not posted to accounting.'))
                    ->schema([Textarea::make('reason')->required()->maxLength(255)])
                    ->action(function (array $data) use ($svc, $doc) {
                        BillingPages::attempt(fn () => $svc()->void($doc(), $data['reason']));
                        $this->done('Voided');
                    }),
                Action::make('deleteDraft')->label('Delete draft')->icon('heroicon-o-trash')->color('danger')
                    ->visible(fn () => $doc()->isDraft() && $this->can('invoices.delete'))
                    ->requiresConfirmation()
                    ->action(function () use ($svc, $doc) {
                        BillingPages::attempt(fn () => $svc()->deleteDraft($doc()));
                        Notification::make()->success()->title(__('Draft deleted'))->send();
                        $this->redirect(static::getResource()::getUrl('index'));
                    }),
            ])->label('More')->button()->color('gray'),
        ];
    }
}
