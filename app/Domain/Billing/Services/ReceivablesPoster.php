<?php

namespace App\Domain\Billing\Services;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Enums\ReceiptMethod;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Shared\Money\Money;

/**
 * Posts customer billing to the ledger (base currency, idempotent) when the Accounting module is on:
 *   invoice / debit note  Dr receivables (customer)   Cr sales by service category, Cr VAT output
 *   credit note           the mirror image
 *   receipt               Dr cash / bank              Cr receivables (customer)
 * Voids post a reversal; nothing posted is edited. Allocations between receipts and invoices
 * do not touch the ledger (both sit on the same receivables account).
 */
class ReceivablesPoster
{
    /** service category code => sales account key */
    public const SALES_KEYS = [
        'flight_ticket' => 'sales.flight', 'dummy_ticket' => 'sales.dummy_ticket',
        'ticket_change' => 'income.reissue_charges', 'ticket_cancellation' => 'income.cancellation_charges',
        'hotel' => 'sales.hotels', 'visa' => 'sales.visas', 'tour' => 'sales.tours', 'holiday' => 'sales.holidays',
        'insurance' => 'sales.insurance', 'transport' => 'sales.transport', 'service_fee' => 'sales.service_fee',
    ];

    public function __construct(private PostingService $posting, private ModuleAccess $modules, private \App\Domain\Accounting\Services\PostingGateway $gateway) {}

    public function enabled(): bool
    {
        return $this->modules->enabled(Module::Accounting);
    }

    public function postDocument(SalesDocument $doc): void
    {
        if (! $this->enabled() || ! $doc->type->isReceivable() && $doc->type !== DocumentType::CreditNote) {
            return;
        }
        $doc->loadMissing(['lines.category', 'customer']);

        $total = Money::round($doc->total_base, 3);
        $tax = Money::round($doc->tax_total_base, 3);
        $isCredit = $doc->type === DocumentType::CreditNote;
        [$dr, $cr] = $isCredit ? ['credit', 'debit'] : ['debit', 'credit'];

        // Group net revenue per account, converting at the document rate; last group absorbs rounding.
        $byAccount = [];
        foreach ($doc->lines as $line) {
            $key = self::SALES_KEYS[$line->category?->code] ?? $this->keyForSource($line) ?? 'sales.other';
            $byAccount[$key] = Money::add($byAccount[$key] ?? '0', $line->line_subtotal);
        }
        $net = Money::round(Money::sub($total, $tax), 3);
        $lines = [['account' => AccountKeys::account('receivables'), $dr => $total, 'party' => $doc->customer, 'description' => $doc->number]];
        $remaining = $net;
        $keys = array_keys($byAccount);
        foreach ($keys as $i => $key) {
            $amount = $i === array_key_last($keys) ? $remaining : Money::round(Money::mul($byAccount[$key], $doc->exchange_rate), 3);
            $remaining = Money::sub($remaining, $amount);
            if (Money::compare($amount, '0') !== 0) {
                $lines[] = ['account' => AccountKeys::account($key), $cr => $amount, 'description' => $doc->number];
            }
        }
        if (Money::compare($tax, '0') > 0) {
            $lines[] = ['account' => AccountKeys::account('vat_output'), $cr => $tax, 'description' => 'VAT '.$doc->number];
        }

        $entry = $this->gateway->submit(
            $isCredit ? 'credit_note' : ($doc->type === DocumentType::DebitNote ? 'debit_note' : 'invoice'),
            $isCredit ? VoucherType::CreditNote : ($doc->type === DocumentType::DebitNote ? VoucherType::DebitNote : VoucherType::Sales),
            $doc->issue_date, "{$doc->type->englishLabel()} {$doc->number} – {$doc->customer->name}", $lines, $doc, "sales_document:{$doc->id}",
        );
        if ($entry instanceof \App\Domain\Accounting\Models\JournalEntry) {
            $doc->forceFill(['journal_entry_id' => $entry->id, 'financially_posted_at' => now()])->save();
        }
    }

    /** Income account for a line billed from a ticket, service booking or one of their events. */
    private function keyForSource(\App\Domain\Billing\Models\SalesDocumentLine $line): ?string
    {
        $class = $line->source_type ? (\Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($line->source_type) ?? $line->source_type) : null;
        if (! $class || ! class_exists($class)) {
            return null;
        }
        $with = match ($class) {
            \App\Domain\Flights\Models\Ticket::class => ['booking'],
            default => [],
        };
        $source = $class::query()->with($with)->find($line->source_id);
        if (! $source) {
            return null;
        }

        return match (true) {
            $source instanceof \App\Domain\Flights\Models\Ticket => $source->booking?->type === \App\Domain\Flights\Enums\BookingType::DummyTicket ? 'sales.dummy_ticket' : 'sales.flight',
            $source instanceof \App\Domain\Flights\Models\TicketEvent => in_array($source->type, [\App\Domain\Flights\Enums\TicketEventType::Reissued, \App\Domain\Flights\Enums\TicketEventType::DateChanged], true)
                ? 'income.reissue_charges' : 'income.cancellation_charges',
            $source instanceof \App\Domain\TravelServices\Models\ServiceBooking => 'sales.'.$source->module->value,
            $source instanceof \App\Domain\TravelServices\Models\ServiceBookingEvent => 'income.cancellation_charges',
            default => null,
        };
    }

    public function postReceipt(Receipt $receipt): void
    {
        if (! $this->enabled()) {
            return;
        }
        $receipt->loadMissing('customer');
        $amount = Money::round($receipt->amount_base, 3);
        $cash = AccountKeys::account($receipt->method === ReceiptMethod::Cash ? 'cash' : 'bank');

        $entry = $this->gateway->submit('receipt', VoucherType::Receipt, $receipt->receipt_date, "Receipt {$receipt->number} – {$receipt->customer->name}", [
            ['account' => $cash, 'debit' => $amount, 'description' => $receipt->reference ?? $receipt->number],
            ['account' => AccountKeys::account('receivables'), 'credit' => $amount, 'party' => $receipt->customer, 'description' => $receipt->number],
        ], $receipt, "receipt:{$receipt->id}");
        if ($entry instanceof \App\Domain\Accounting\Models\JournalEntry) {
            $receipt->forceFill(['journal_entry_id' => $entry->id, 'financially_posted_at' => now()])->save();
        }
    }

    /** Reverse the posting of a voided document or receipt (no-op when it was never posted). */
    public function reverse(SalesDocument|Receipt $record, string $reason): void
    {
        if ($record->journal_entry_id) {
            $this->posting->reverse($record->journalEntry()->firstOrFail(), now()->toDateString(), "Void {$record->number}: {$reason}");
        } else {
            $this->gateway->cancel(($record instanceof Receipt ? 'receipt:' : 'sales_document:').$record->id, "Voided before verification: {$reason}");
        }
    }

    /** For the account mapping screen and validation. */
    public static function cashAccountFor(ReceiptMethod $method): Account
    {
        return AccountKeys::account($method === ReceiptMethod::Cash ? 'cash' : 'bank');
    }
}
