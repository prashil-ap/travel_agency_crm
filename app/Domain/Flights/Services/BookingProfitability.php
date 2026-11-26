<?php

namespace App\Domain\Flights\Services;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocumentLine;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Shared\Money\Money;
use Illuminate\Support\Collection;

/**
 * Booking profitability in base currency, from the ticket records themselves:
 *   revenue = selling prices + customer charges − customer refunds
 *   cost    = purchase costs + supplier charges − supplier refunds
 * One fare per reissue chain (replaced tickets are skipped); void tickets count for nothing.
 * "Invoiced" is the net value of issued invoice lines billed from the booking's tickets and events,
 * so un-billed revenue is visible.
 */
class BookingProfitability
{
    /** @return array{revenue:string, cost:string, profit:string, margin:?string, invoiced:string, not_invoiced:string, tickets:int, posted:int} */
    public function forBooking(Booking $booking): array
    {
        return $this->summarise(collect([$booking->id]))[$booking->id] ?? $this->empty();
    }

    /**
     * Bookings dated in a period, most profitable first, with totals.
     *
     * @return array{rows: list<array>, totals: array}
     */
    public function report(string $from, string $to): array
    {
        $bookings = Booking::with('customer')->whereBetween('booking_date', [$from, $to])->orderBy('booking_date')->get();
        $figures = $this->summarise($bookings->pluck('id'));

        $rows = $bookings->map(fn (Booking $b) => [
            'id' => $b->id, 'reference' => $b->reference, 'pnr' => $b->pnr, 'date' => $b->booking_date->toDateString(),
            'customer' => $b->customer?->name, 'type' => $b->type->value,
        ] + ($figures[$b->id] ?? $this->empty()))->filter(fn ($r) => $r['tickets'] > 0)->values();

        $totals = $this->empty();
        foreach ($rows as $r) {
            foreach (['revenue', 'cost', 'profit', 'invoiced', 'not_invoiced'] as $k) {
                $totals[$k] = Money::round(Money::add($totals[$k], $r[$k]), 3);
            }
            $totals['tickets'] += $r['tickets'];
            $totals['posted'] += $r['posted'];
        }
        $totals['margin'] = $this->margin($totals['profit'], $totals['revenue']);

        return ['rows' => $rows->sortByDesc(fn ($r) => (float) $r['profit'])->values()->all(), 'totals' => $totals];
    }

    /** @param Collection<int,int> $bookingIds @return array<int,array> */
    private function summarise(Collection $bookingIds): array
    {
        if ($bookingIds->isEmpty()) {
            return [];
        }
        $tickets = Ticket::whereIn('booking_id', $bookingIds)->whereNotIn('status', [TicketStatus::Void->value])->get();
        $events = TicketEvent::whereIn('booking_id', $bookingIds)->get();

        // Invoiced net value (excl. VAT, base) of issued invoice/debit-note lines sourced from these tickets/events.
        $ticketMorph = (new Ticket)->getMorphClass();
        $eventMorph = (new TicketEvent)->getMorphClass();
        $lines = SalesDocumentLine::query()
            ->with('document')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('source_type', $ticketMorph)->whereIn('source_id', $tickets->pluck('id')->merge(Ticket::whereIn('booking_id', $bookingIds)->pluck('id'))))
                ->orWhere(fn ($q) => $q->where('source_type', $eventMorph)->whereIn('source_id', $events->pluck('id'))))
            ->whereHas('document', fn ($q) => $q->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
                ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid, DocumentStatus::Paid]))
            ->get();
        $ticketBooking = Ticket::whereIn('booking_id', $bookingIds)->pluck('booking_id', 'id');
        $eventBooking = $events->pluck('booking_id', 'id');

        $out = [];
        foreach ($bookingIds as $id) {
            $out[$id] = $this->empty();
        }
        foreach ($tickets as $t) {
            $out[$t->booking_id]['tickets']++;
            if ($t->isPosted()) {
                $out[$t->booking_id]['posted']++;
            }
            if ($t->status === TicketStatus::Reissued) {
                continue; // its fare carries over to the replacement ticket
            }
            $out[$t->booking_id]['revenue'] = Money::add($out[$t->booking_id]['revenue'], $t->selling_price_base);
            $out[$t->booking_id]['cost'] = Money::add($out[$t->booking_id]['cost'], $t->purchase_cost_base);
        }
        foreach ($events as $e) {
            $b = $e->booking_id;
            $out[$b]['revenue'] = Money::sub(Money::add($out[$b]['revenue'], $e->customer_charge_base ?? '0'), $e->customer_refund_base ?? '0');
            $out[$b]['cost'] = Money::sub(Money::add($out[$b]['cost'], $e->supplier_charge_base ?? '0'), $e->supplier_refund_base ?? '0');
        }
        foreach ($lines as $l) {
            $b = $l->source_type === $ticketMorph ? ($ticketBooking[$l->source_id] ?? null) : ($eventBooking[$l->source_id] ?? null);
            if ($b !== null) {
                $out[$b]['invoiced'] = Money::add($out[$b]['invoiced'], Money::mul($l->line_subtotal, $l->document->exchange_rate));
            }
        }

        foreach ($out as &$r) {
            $r['revenue'] = Money::round($r['revenue'], 3);
            $r['cost'] = Money::round($r['cost'], 3);
            $r['profit'] = Money::round(Money::sub($r['revenue'], $r['cost']), 3);
            $r['invoiced'] = Money::round($r['invoiced'], 3);
            $gap = Money::sub($r['revenue'], $r['invoiced']);
            $r['not_invoiced'] = Money::compare($gap, '0') > 0 ? Money::round($gap, 3) : '0.000';
            $r['margin'] = $this->margin($r['profit'], $r['revenue']);
        }

        return $out;
    }

    private function margin(string $profit, string $revenue): ?string
    {
        return Money::compare($revenue, '0') > 0 ? bcdiv(bcmul($profit, '100', 4), $revenue, 1) : null;
    }

    private function empty(): array
    {
        return ['revenue' => '0.000', 'cost' => '0.000', 'profit' => '0.000', 'margin' => null, 'invoiced' => '0.000', 'not_invoiced' => '0.000', 'tickets' => 0, 'posted' => 0];
    }
}
