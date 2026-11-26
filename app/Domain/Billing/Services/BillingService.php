<?php

namespace App\Domain\Billing\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Enums\ReceiptMethod;
use App\Domain\Billing\Exceptions\BillingRuleViolation;
use App\Domain\Billing\Models\DocumentAllocation;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\SalesDocumentLine;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\MasterData\Models\Currency;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Quotations, invoices, credit/debit notes, receipts and allocations.
 * Rules: drafts are editable; issuing numbers, snapshots and locks a document; corrections use
 * credit/debit notes or void (only when nothing is allocated; a posted document is voided by a
 * reversal entry). Invoices and debit notes are checked against the customer's credit policy.
 */
class BillingService
{
    /** Billable sources (alias => model). Each source can be on at most one live invoice/debit note line. */
    public const SOURCES = [
        'ticket' => Ticket::class,
        'ticket_event' => TicketEvent::class,
        'service' => ServiceBooking::class,
        'service_event' => ServiceBookingEvent::class,
    ];

    public function __construct(
        private DocumentNumberer $numbers,
        private ExchangeRateService $fx,
        private BillingSettings $settings,
        private AuditLogger $audit,
        private ReceivablesPoster $poster,
        private \App\Domain\Parties\Services\CustomerCreditService $credit,
    ) {}

    // ================================================================ drafts

    /**
     * @param  array{customer_id:int, issue_date?:string, due_date?:?string, valid_until?:?string, currency?:string, related_document_id?:?int, customer_reference?:?string, notes?:?string, terms?:?string}  $data
     * @param  list<array>  $lines
     */
    public function createDraft(DocumentType $type, array $data, array $lines): SalesDocument
    {
        $this->authorize($type === DocumentType::CreditNote ? 'invoices.credit_notes' : 'invoices.create');

        $customer = Customer::find($data['customer_id'] ?? null) ?? throw new BillingRuleViolation('Select a valid customer.');
        if ($customer->status !== PartyStatus::Active) {
            throw new BillingRuleViolation('This customer is inactive.');
        }

        return DB::transaction(function () use ($type, $data, $lines, $customer) {
            $doc = new SalesDocument(Arr::only($data, ['customer_id', 'related_document_id', 'customer_reference', 'notes', 'terms']));
            $doc->forceFill([
                'type' => $type,
                'status' => DocumentStatus::Draft,
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'currency' => strtoupper($data['currency'] ?? $customer->currency ?? $this->fx->baseCurrency()),
                'created_by' => auth()->id(),
            ]);
            $this->applyDates($doc, $data, $customer);
            $doc->terms ??= $type === DocumentType::Quotation || $type === DocumentType::Invoice ? $this->settings->get('invoice_terms') : null;
            $this->assertRelated($doc);
            $doc->save();

            $this->replaceLines($doc, $lines);
            $this->audit->log('billing.draft_created', $doc, null, ['type' => $type->value, 'total' => $doc->total]);

            return $doc->load('lines');
        });
    }

    public function updateDraft(SalesDocument $doc, array $data, ?array $lines = null): SalesDocument
    {
        $this->authorize($doc->type === DocumentType::CreditNote ? 'invoices.credit_notes' : 'invoices.update');

        return DB::transaction(function () use ($doc, $data, $lines) {
            $doc = SalesDocument::lockForUpdate()->findOrFail($doc->id);
            if (! $doc->isDraft()) {
                throw new BillingRuleViolation('Only drafts can be edited.');
            }
            if (isset($data['customer_id']) && (int) $data['customer_id'] !== $doc->customer_id && $doc->lines()->whereNotNull('source_id')->exists()) {
                throw new BillingRuleViolation('Remove booking lines before changing the customer.');
            }

            $doc->fill(Arr::only($data, ['customer_id', 'related_document_id', 'customer_reference', 'notes', 'terms', 'issue_date', 'due_date', 'valid_until']));
            if (isset($data['currency'])) {
                $doc->currency = strtoupper($data['currency']);
            }
            $this->applyDates($doc, $data, $doc->customer);
            $this->assertRelated($doc);
            $doc->save();

            if ($lines !== null) {
                $this->replaceLines($doc, $lines);
            }

            return $doc->load('lines');
        });
    }

    public function deleteDraft(SalesDocument $doc): void
    {
        $this->authorize('invoices.delete');
        if (! $doc->isDraft()) {
            throw new BillingRuleViolation('Only drafts can be deleted; void issued documents instead.');
        }
        DB::transaction(function () use ($doc) {
            $this->audit->log('billing.draft_deleted', $doc, ['type' => $doc->type->value, 'total' => $doc->total]);
            $doc->lines()->delete();
            $doc->delete();
        });
    }

    // ================================================================ issue & lifecycle

    /** Number, snapshot and lock the document (quotations become "Sent"). */
    /** @param ?string $creditOverride reason, required when the charge breaks the customer's credit policy */
    public function issue(SalesDocument $doc, ?string $creditOverride = null): SalesDocument
    {
        $this->authorize($doc->type === DocumentType::CreditNote ? 'invoices.credit_notes' : 'invoices.create');

        return DB::transaction(function () use ($doc, $creditOverride) {
            $doc = SalesDocument::lockForUpdate()->findOrFail($doc->id);
            if (! $doc->isDraft()) {
                throw new BillingRuleViolation('This document has already been issued.');
            }
            if (! $doc->lines()->exists() || Money::compare($doc->total, '0') <= 0) {
                throw new BillingRuleViolation('Add at least one line with a value before issuing.');
            }
            $this->assertRelated($doc);
            $this->assertSourcesFree($doc);

            if ($doc->type === DocumentType::CreditNote) {
                $invoice = SalesDocument::lockForUpdate()->findOrFail($doc->related_document_id);
                $credited = SalesDocument::where('related_document_id', $invoice->id)->where('type', DocumentType::CreditNote)
                    ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::Paid])->sum('total');
                if (Money::compare(Money::add($credited, $doc->total), $invoice->total) > 0) {
                    throw new BillingRuleViolation('Credit notes cannot exceed the original invoice total.');
                }
            }

            $rate = $this->fx->rateFor($doc->currency, $doc->issue_date);
            $baseDecimals = Currency::decimalsFor($this->fx->baseCurrency());
            // Lock the customer so concurrent charges are validated one after another.
            $customer = Customer::lockForUpdate()->findOrFail($doc->customer_id);
            $override = null;
            if ($doc->type->isReceivable()) {
                $override = $this->credit->assertCanCharge($customer, Money::round(Money::mul($doc->total, $rate), $baseDecimals), $doc, $creditOverride);
            }

            $doc->forceFill([
                'number' => $this->numbers->next($doc->type->sequenceKey()),
                'status' => $doc->type === DocumentType::Quotation ? DocumentStatus::Sent : DocumentStatus::Issued,
                'exchange_rate' => $rate,
                'total_base' => Money::round(Money::mul($doc->total, $rate), $baseDecimals),
                'tax_total_base' => Money::round(Money::mul($doc->tax_total, $rate), $baseDecimals),
                'customer_snapshot' => [
                    'name' => $customer->name, 'legal_name' => $customer->legal_name, 'code' => $customer->code,
                    'address' => trim(implode(', ', array_filter([$customer->address, $customer->city, $customer->country]))),
                    'phone' => $customer->phone, 'email' => $customer->email,
                    'tax_number' => $customer->tax_number, 'cr_number' => $customer->cr_number,
                ],
                'seller_snapshot' => $this->settings->sellerSnapshot(),
                'issued_at' => now(),
                'issued_by' => auth()->id(),
                'credit_override_reason' => $override,
                'credit_override_by' => $override ? auth()->id() : null,
            ])->save();

            $this->audit->log('billing.issued', $doc, null, [
                'number' => $doc->number, 'type' => $doc->type->value, 'total' => $doc->total, 'currency' => $doc->currency,
            ]);

            // A credit note settles its invoice first; any remainder stays as customer credit.
            if ($doc->type === DocumentType::CreditNote) {
                $invoice = SalesDocument::findOrFail($doc->related_document_id);
                $apply = Money::compare($doc->total, $invoice->outstanding()) > 0 ? $invoice->outstanding() : $doc->total;
                if (Money::compare($apply, '0') > 0) {
                    $this->allocate($doc, $invoice, $apply, $doc->issue_date);
                }
                $this->refreshStatus($doc);
            }
            $this->poster->postDocument($doc);
            $issued = $doc;
            DB::afterCommit(fn () => app(\App\Domain\Notifications\FinancialAlerts::class)->afterCharge($issued));

            return $doc;
        });
    }

    public function markQuotation(SalesDocument $quote, DocumentStatus $to): SalesDocument
    {
        $this->authorize('invoices.update');
        if ($quote->type !== DocumentType::Quotation || ! in_array($to, [DocumentStatus::Accepted, DocumentStatus::Declined], true)
            || ! in_array($quote->status, [DocumentStatus::Sent, DocumentStatus::Accepted], true)) {
            throw new BillingRuleViolation('This quotation cannot be marked '.$to->label().'.');
        }
        $quote->forceFill(['status' => $to])->save();
        $this->audit->log('billing.quotation_'.$to->value, $quote);

        return $quote;
    }

    /** Copy a quotation into a new draft invoice (keeps booking sources). */
    public function convertQuotation(SalesDocument $quote): SalesDocument
    {
        $this->authorize('invoices.create');
        if ($quote->type !== DocumentType::Quotation || ! in_array($quote->status, [DocumentStatus::Sent, DocumentStatus::Accepted], true)) {
            throw new BillingRuleViolation('Only sent or accepted quotations can be converted.');
        }

        return DB::transaction(function () use ($quote) {
            $lines = $quote->lines->map(fn (SalesDocumentLine $l) => [
                'description' => $l->description, 'quantity' => $l->quantity, 'unit_price' => $l->unit_price,
                'discount_amount' => $l->discount_amount, 'tax_rate_id' => $l->tax_rate_id,
                'service_category_id' => $l->service_category_id,
                'source' => $l->source_type ? array_search($l->source_type, self::SOURCES, true).':'.$l->source_id : null,
            ])->all();

            $invoice = $this->createDraft(DocumentType::Invoice, [
                'customer_id' => $quote->customer_id, 'currency' => $quote->currency, 'related_document_id' => $quote->id,
                'customer_reference' => $quote->customer_reference, 'notes' => $quote->notes, 'terms' => $quote->terms,
            ], $lines);

            $quote->forceFill(['status' => DocumentStatus::Converted])->save();
            $this->audit->log('billing.quotation_converted', $quote, null, ['invoice_id' => $invoice->id]);

            return $invoice;
        });
    }

    public function void(SalesDocument $doc, string $reason): SalesDocument
    {
        $this->authorize('invoices.void');

        return DB::transaction(function () use ($doc, $reason) {
            $doc = SalesDocument::lockForUpdate()->findOrFail($doc->id);
            if ($doc->isDraft() || $doc->status === DocumentStatus::Void) {
                throw new BillingRuleViolation('Only issued documents can be voided (delete drafts instead).');
            }
            if ($doc->allocationsReceived()->exists()) {
                throw new BillingRuleViolation('Payments or credit notes are allocated to this document. Remove them first.');
            }
            if (trim($reason) === '') {
                throw new BillingRuleViolation('A reason is required.');
            }

            $affected = $doc->allocationsMade()->pluck('sales_document_id')->all();
            $doc->allocationsMade()->delete(); // a voided credit note releases what it settled
            $doc->forceFill(['status' => DocumentStatus::Void, 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr(trim($reason), 0, 255)])->save();
            $this->poster->reverse($doc, $doc->void_reason);
            foreach (SalesDocument::whereIn('id', $affected)->get() as $target) {
                $this->refreshStatus($target);
            }

            $this->audit->log('billing.voided', $doc, null, ['number' => $doc->number, 'reason' => $doc->void_reason]);

            return $doc;
        });
    }

    // ================================================================ receipts & allocations

    /**
     * Record money received; optionally allocate it to invoices/debit notes in the same call
     * (split across several invoices, or partial). Unallocated remainder is a customer advance.
     *
     * @param  array{customer_id:int, receipt_date?:string, currency?:string, amount:string, method:string, reference?:?string, notes?:?string}  $data
     * @param  list<array{document_id:int, amount:string}>  $allocations
     */
    public function recordReceipt(array $data, array $allocations = []): Receipt
    {
        $this->authorize('receipts.create');

        $customer = Customer::find($data['customer_id'] ?? null) ?? throw new BillingRuleViolation('Select a valid customer.');
        $method = ReceiptMethod::tryFrom($data['method'] ?? '') ?? throw new BillingRuleViolation('Select a payment method.');
        $currency = strtoupper($data['currency'] ?? $customer->currency ?? $this->fx->baseCurrency());
        $amount = Money::round($data['amount'] ?? '0', Currency::decimalsFor($currency));
        if (Money::compare($amount, '0') <= 0) {
            throw new BillingRuleViolation('Receipt amount must be greater than zero.');
        }
        if (in_array($method, [ReceiptMethod::Cheque, ReceiptMethod::BankTransfer], true) && empty($data['reference'])) {
            throw new BillingRuleViolation('Enter the cheque number or transfer reference.');
        }

        $allocations = array_values(array_filter($allocations, fn ($a) => ! empty($a['document_id']) && Money::compare($a['amount'] ?? '0', '0') > 0));
        $allocTotal = Money::add('0', ...array_column($allocations, 'amount'));
        if (Money::compare($allocTotal, $amount) > 0) {
            throw new BillingRuleViolation('Allocations cannot exceed the amount received.');
        }

        return DB::transaction(function () use ($data, $customer, $method, $currency, $amount, $allocations) {
            $date = $data['receipt_date'] ?? now()->toDateString();
            $conv = $this->fx->toBase($amount, $currency, $date);

            $receipt = new Receipt(['customer_id' => $customer->id, 'receipt_date' => $date, 'currency' => $currency,
                'amount' => $amount, 'method' => $method, 'reference' => $data['reference'] ?? null, 'notes' => $data['notes'] ?? null]);
            $receipt->forceFill([
                'number' => $this->numbers->next('receipt'), 'exchange_rate' => $conv['rate'], 'amount_base' => $conv['base_amount'],
                'status' => 'issued', 'created_by' => auth()->id(),
            ])->save();

            foreach ($allocations as $a) {
                $doc = SalesDocument::lockForUpdate()->find($a['document_id']) ?? throw new BillingRuleViolation('Invoice not found.');
                $this->allocate($receipt, $doc, $a['amount'], $date);
            }
            $this->poster->postReceipt($receipt);

            $this->audit->log('billing.receipt_recorded', $receipt, null, [
                'number' => $receipt->number, 'amount' => $amount, 'currency' => $currency, 'method' => $method->value,
            ]);

            return $receipt->load('allocations');
        });
    }

    /** Allocate an existing receipt's or credit note's unallocated balance. */
    public function allocateExisting(Receipt|SalesDocument $from, SalesDocument $to, string|int $amount): DocumentAllocation
    {
        $this->authorize($from instanceof Receipt ? 'receipts.create' : 'invoices.credit_notes');

        return DB::transaction(function () use ($from, $to, $amount) {
            $from = $from::lockForUpdate()->findOrFail($from->id);
            $to = SalesDocument::lockForUpdate()->findOrFail($to->id);

            return $this->allocate($from, $to, $amount, now()->toDateString());
        });
    }

    public function voidReceipt(Receipt $receipt, string $reason): Receipt
    {
        $this->authorize('invoices.void');

        return DB::transaction(function () use ($receipt, $reason) {
            $receipt = Receipt::lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->isVoid()) {
                throw new BillingRuleViolation('This receipt is already void.');
            }
            if (trim($reason) === '') {
                throw new BillingRuleViolation('A reason is required.');
            }

            $affected = $receipt->allocations()->pluck('sales_document_id')->all();
            $receipt->allocations()->delete();
            $receipt->forceFill(['status' => 'void', 'voided_at' => now(), 'voided_by' => auth()->id(), 'void_reason' => mb_substr(trim($reason), 0, 255)])->save();
            $this->poster->reverse($receipt, $receipt->void_reason);
            foreach (SalesDocument::whereIn('id', $affected)->get() as $doc) {
                $this->refreshStatus($doc);
            }
            $this->audit->log('billing.receipt_voided', $receipt, null, ['number' => $receipt->number, 'reason' => $receipt->void_reason]);

            return $receipt;
        });
    }

    // ================================================================ statement

    /**
     * Customer statement in one currency, built from issued documents and receipts.
     * (Phase 11 adds the ledger-based customer ledger; figures must agree.)
     *
     * @return array{opening:string, closing:string, lines:list<array{date:string, type:string, number:string, description:?string, debit:string, credit:string, balance:string}>}
     */
    public function statement(Customer $customer, string $currency, string $from, string $to): array
    {
        $this->authorize('invoices.view');
        $currency = strtoupper($currency);

        $docs = SalesDocument::where('customer_id', $customer->id)->where('currency', $currency)
            ->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote, DocumentType::CreditNote])
            ->whereNotIn('status', [DocumentStatus::Draft, DocumentStatus::Void])
            ->whereDate('issue_date', '<=', $to)->get();
        $receipts = Receipt::where('customer_id', $customer->id)->where('currency', $currency)->where('status', 'issued')
            ->whereDate('receipt_date', '<=', $to)->get();

        $entries = collect();
        foreach ($docs as $d) {
            $isCredit = $d->type === DocumentType::CreditNote;
            $entries->push(['date' => $d->issue_date->toDateString(), 'type' => $d->type->label(), 'number' => $d->number,
                'description' => $d->customer_reference, 'debit' => $isCredit ? '0' : $d->total, 'credit' => $isCredit ? $d->total : '0', 'sort' => $d->issued_at?->timestamp]);
        }
        foreach ($receipts as $r) {
            $entries->push(['date' => $r->receipt_date->toDateString(), 'type' => 'Receipt ('.$r->method->label().')', 'number' => $r->number,
                'description' => $r->reference, 'debit' => '0', 'credit' => $r->amount, 'sort' => $r->created_at?->timestamp]);
        }

        $entries = $entries->sortBy([['date', 'asc'], ['sort', 'asc']])->values();
        $opening = '0';
        $lines = [];
        $balance = null;
        foreach ($entries as $e) {
            $delta = Money::sub($e['debit'], $e['credit']);
            if ($e['date'] < $from) {
                $opening = Money::add($opening, $delta);

                continue;
            }
            $balance = Money::add($balance ?? $opening, $delta);
            $lines[] = Arr::except($e, 'sort') + ['balance' => Money::round($balance, 3)];
            $lines[array_key_last($lines)]['debit'] = Money::round($e['debit'], 3);
            $lines[array_key_last($lines)]['credit'] = Money::round($e['credit'], 3);
        }

        return ['opening' => Money::round($opening, 3), 'closing' => Money::round($balance ?? $opening, 3), 'lines' => $lines];
    }

    // ================================================================ internals

    private function allocate(Receipt|SalesDocument $from, SalesDocument $to, string|int $amount, mixed $date): DocumentAllocation
    {
        $amount = Money::round($amount, 3);
        if (Money::compare($amount, '0') <= 0) {
            throw new BillingRuleViolation('Allocation amount must be greater than zero.');
        }
        if (! $to->type->isReceivable() || ! $to->status->isFinal() || $to->status === DocumentStatus::Paid) {
            throw new BillingRuleViolation("{$to->displayNumber()} is not open for payment.");
        }
        if ($to->customer_id !== $from->customer_id) {
            throw new BillingRuleViolation('Payments can only settle documents of the same customer.');
        }
        if ($to->currency !== $from->currency) {
            throw new BillingRuleViolation("{$to->number} is in {$to->currency}; record the payment in that currency.");
        }
        if (Money::compare($amount, $to->outstanding()) > 0) {
            throw new BillingRuleViolation("Only {$to->currency} {$to->outstanding()} is outstanding on {$to->number}.");
        }
        $available = $from instanceof Receipt ? $from->unallocated() : $from->unapplied();
        if ($from instanceof Receipt && $from->isVoid() || Money::compare($amount, $available) > 0) {
            throw new BillingRuleViolation('Not enough unallocated balance.');
        }

        $allocation = $from->allocations()->create([
            'sales_document_id' => $to->id, 'amount' => $amount,
            'allocated_on' => Carbon::parse($date)->toDateString(), 'created_by' => auth()->id(),
        ]);
        $this->refreshStatus($to);

        return $allocation;
    }

    public function refreshStatus(SalesDocument $doc): void
    {
        if (! $doc->status->isFinal()) {
            return;
        }
        if ($doc->type->isReceivable()) {
            $paid = Money::add('0', ...$doc->allocationsReceived()->pluck('amount')->all());
            $status = match (true) {
                Money::compare($paid, $doc->total) >= 0 => DocumentStatus::Paid,
                Money::compare($paid, '0') > 0 => DocumentStatus::PartiallyPaid,
                default => DocumentStatus::Issued,
            };
        } elseif ($doc->type === DocumentType::CreditNote) {
            $status = Money::compare($doc->unapplied(), '0') <= 0 ? DocumentStatus::Paid : DocumentStatus::Issued;
        } else {
            return;
        }
        if ($status !== $doc->status) {
            $doc->forceFill(['status' => $status])->save();
        }
    }

    private function replaceLines(SalesDocument $doc, array $lines): void
    {
        $decimals = Currency::decimalsFor($doc->currency);
        $canDiscount = (bool) auth()->user()?->can('invoices.discount');
        $doc->lines()->delete();

        $computed = [];
        foreach (array_values($lines) as $i => $line) {
            $n = $i + 1;
            [$sourceType, $sourceId] = $this->resolveSource($line['source'] ?? null, $doc);

            $description = trim((string) ($line['description'] ?? ''));
            if ($description === '') {
                throw new BillingRuleViolation("Line {$n}: description is required.");
            }
            $discount = $line['discount_amount'] ?? '0';
            if (Money::compare($discount ?: '0', '0') > 0 && ! $canDiscount) {
                throw new AuthorizationException('You are not allowed to give discounts.');
            }
            $tax = null;
            if (! empty($line['tax_rate_id'])) {
                $tax = TaxRate::where('is_active', true)->find($line['tax_rate_id']) ?? throw new BillingRuleViolation("Line {$n}: invalid tax rate.");
            }

            $calc = DocumentCalculator::line($line['quantity'] ?? '1', $line['unit_price'] ?? '0', $discount ?: '0', $tax?->rate ?? '0', $decimals);

            $doc->lines()->create([
                'line_no' => $n, 'description' => mb_substr($description, 0, 500),
                'service_category_id' => $line['service_category_id'] ?? null,
                'source_type' => $sourceType, 'source_id' => $sourceId,
                'quantity' => Money::round($line['quantity'] ?? '1', 3), 'unit_price' => Money::round($line['unit_price'] ?? '0', $decimals),
                'discount_amount' => Money::round($discount ?: '0', $decimals),
                'tax_rate_id' => $tax?->id, 'tax_rate' => $tax?->rate ?? '0',
                'line_subtotal' => $calc['line_subtotal'], 'tax_amount' => $calc['tax_amount'], 'line_total' => $calc['line_total'],
            ]);
            $computed[] = $calc + ['discount_amount' => Money::round($discount ?: '0', $decimals)];
        }

        $doc->forceFill(DocumentCalculator::totals($computed, $decimals))->save();
    }

    /** @return array{0:?string, 1:?int} */
    private function resolveSource(?string $source, SalesDocument $doc): array
    {
        if (! $source) {
            return [null, null];
        }
        [$alias, $id] = array_pad(explode(':', $source, 2), 2, null);
        $class = self::SOURCES[$alias] ?? throw new BillingRuleViolation('Unknown billing source.');
        /** @var Model|null $model */
        $model = $class::find($id) ?? throw new BillingRuleViolation('Billing source not found.');

        $customerId = match (true) {
            $model instanceof Ticket => $model->booking->customer_id,
            $model instanceof TicketEvent => $model->ticket?->booking?->customer_id,
            $model instanceof ServiceBooking => $model->customer_id,
            $model instanceof ServiceBookingEvent => ServiceBooking::find($model->service_booking_id)?->customer_id,
        };
        if ($customerId !== $doc->customer_id) {
            throw new BillingRuleViolation('Booking lines must belong to the document customer.');
        }

        return [$model->getMorphClass(), $model->getKey()];
    }

    /** A booking item can be on only one live invoice/debit note. */
    private function assertSourcesFree(SalesDocument $doc): void
    {
        if (! $doc->type->isReceivable()) {
            return;
        }
        foreach ($doc->lines()->whereNotNull('source_type')->get() as $line) {
            $taken = SalesDocumentLine::where('source_type', $line->source_type)->where('source_id', $line->source_id)
                ->where('sales_document_id', '!=', $doc->id)
                ->whereHas('document', fn ($q) => $q->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
                    ->whereNotIn('status', [DocumentStatus::Draft, DocumentStatus::Void]))
                ->with('document')->first();
            if ($taken) {
                throw new BillingRuleViolation("Line \"{$line->description}\" is already billed on {$taken->document->number}.");
            }
        }
    }

    private function assertRelated(SalesDocument $doc): void
    {
        if ($doc->type === DocumentType::CreditNote) {
            $invoice = $doc->related_document_id ? SalesDocument::find($doc->related_document_id) : null;
            if (! $invoice || ! $invoice->type->isReceivable() || ! $invoice->status->isFinal()) {
                throw new BillingRuleViolation('A credit note must reference an issued invoice or debit note.');
            }
            if ($invoice->customer_id !== $doc->customer_id || $invoice->currency !== $doc->currency) {
                throw new BillingRuleViolation('A credit note must have the same customer and currency as its invoice.');
            }
        }
        if ($doc->type === DocumentType::DebitNote && $doc->related_document_id) {
            $invoice = SalesDocument::find($doc->related_document_id);
            if (! $invoice || $invoice->customer_id !== $doc->customer_id) {
                throw new BillingRuleViolation('A debit note can only reference an invoice of the same customer.');
            }
        }
    }

    private function applyDates(SalesDocument $doc, array $data, Customer $customer): void
    {
        $issue = Carbon::parse($doc->issue_date);
        if ($doc->type->isReceivable()) {
            $terms = $customer->credit_enabled ? $customer->payment_terms_days : (int) $this->settings->get('default_due_days');
            $doc->due_date = $data['due_date'] ?? $doc->due_date ?? $issue->copy()->addDays($terms)->toDateString();
            if (Carbon::parse($doc->due_date)->lt($issue)) {
                throw new BillingRuleViolation('Due date cannot be before the issue date.');
            }
        }
        if ($doc->type === DocumentType::Quotation) {
            $doc->valid_until = $data['valid_until'] ?? $doc->valid_until ?? $issue->copy()->addDays((int) $this->settings->get('quotation_valid_days'))->toDateString();
        }
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
