<?php

namespace App\Domain\Flights\Services;

use App\Domain\Accounting\AccountKeys;
use App\Domain\Accounting\Enums\VoucherType;
use App\Domain\Accounting\Exceptions\PostingRejected;
use App\Domain\Accounting\Services\PostingService;
use App\Domain\Audit\AuditLogger;
use App\Domain\Flights\Enums\BookingType;
use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Shared\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Supplier side of ticket accounting (base currency, idempotent). The customer side — selling
 * price, customer charges and customer refunds — is recognised through invoices and credit notes,
 * so nothing here touches sales or receivables.
 *
 *   ticket purchase     Dr ticket costs (dummy ticket costs)      Cr supplier payables (booking supplier)
 *   supplier charge     Dr cancellation costs / reissue charges   Cr supplier payables
 *   supplier refund     Dr supplier payables                      Cr ticket costs
 *
 * A reissue chain carries one fare, so its purchase cost is posted once (on the original ticket);
 * posting any ticket of the chain posts the whole chain. Once posted, a ticket's financial fields
 * are frozen and later events on it are posted as they happen.
 */
class TicketPostingService
{
    public function __construct(private PostingService $posting, private ModuleAccess $modules, private AuditLogger $audit, private \App\Domain\Accounting\Services\PostingGateway $gateway) {}

    public function enabled(): bool
    {
        return $this->modules->enabled(Module::Accounting);
    }

    /** Post every unposted ticket of a booking. @return int tickets posted */
    public function postBooking(Booking $booking): int
    {
        $this->authorize();
        $count = 0;
        foreach ($booking->tickets()->whereNull('financially_posted_at')->where('status', '!=', TicketStatus::Void->value)->get() as $ticket) {
            if (! $ticket->fresh()->isPosted()) {
                $count += $this->post($ticket, false);
            }
        }

        return $count;
    }

    /** @return int tickets posted (the whole reissue chain) */
    public function post(Ticket $ticket, bool $authorize = true): int
    {
        if ($authorize) {
            $this->authorize();
        }
        if (! $this->enabled()) {
            throw new PostingRejected('Turn on the Finance & Accounting module to post tickets.');
        }

        return DB::transaction(function () use ($ticket) {
            $root = Ticket::lockForUpdate()->with('booking.supplier')->findOrFail($ticket->id);
            while ($root->original_ticket_id) {
                $root = Ticket::lockForUpdate()->with('booking.supplier')->findOrFail($root->original_ticket_id);
            }
            if ($root->status === TicketStatus::Void) {
                throw new PostingRejected('Void tickets are never posted.');
            }
            $booking = $root->booking;
            if (! $booking->supplier_id) {
                throw new PostingRejected("Set the supplier on booking {$booking->reference} before posting its tickets.");
            }

            $chain = [$root];
            for ($t = $root; $next = Ticket::lockForUpdate()->where('original_ticket_id', $t->id)->first(); $t = $next) {
                $chain[] = $next;
            }

            $posted = 0;
            foreach ($chain as $i => $t) {
                if ($t->isPosted()) {
                    continue;
                }
                $entryId = null;
                if ($i === 0 && Money::compare($t->purchase_cost_base, '0') > 0) {
                    $entry = $this->posting->post(VoucherType::Purchase, $t->issue_date,
                        "Ticket {$t->ticket_number} – {$booking->reference}",
                        [
                            ['account' => $this->costAccount($booking), 'debit' => $t->purchase_cost_base, 'description' => "Ticket {$t->ticket_number}"],
                            ['account' => AccountKeys::account('payables'), 'credit' => $t->purchase_cost_base, 'party' => $booking->supplier, 'description' => "Ticket {$t->ticket_number} ({$booking->reference})"],
                        ], $t, "ticket:{$t->id}");
                    $entryId = $entry->id;
                }
                $t->forceFill(['financially_posted_at' => now(), 'journal_entry_id' => $entryId])->save();
                $posted++;
                foreach ($t->events()->whereNull('financially_posted_at')->orderBy('id')->get() as $event) {
                    $this->postEvent($event, $booking);
                }
            }
            if ($posted) {
                $this->audit->log('ticket.posted', $root, null, ['tickets' => collect($chain)->pluck('ticket_number')->all()]);
            }

            return $posted;
        });
    }

    /**
     * Post the supplier side of one event. Called for pending events when a ticket is posted, and by
     * TicketService right after recording an event on an already-posted ticket.
     */
    public function postEvent(TicketEvent $event, ?Booking $booking = null): void
    {
        if ($event->financially_posted_at || ! $this->enabled()) {
            return;
        }
        $ticket = Ticket::with('booking.supplier')->findOrFail($event->ticket_id);
        $booking ??= $ticket->booking;
        $number = $ticket->ticket_number;
        $label = $event->type->value === 'date_changed' ? 'Date change' : ucfirst($event->type->value);
        $lines = [];

        if (Money::compare($event->supplier_charge_base ?? '0', '0') > 0) {
            $chargeKey = in_array($event->type, [TicketEventType::Reissued, TicketEventType::DateChanged], true) ? 'cost.reissue_charges' : 'cost.cancellation_charges';
            $lines[] = ['account' => AccountKeys::account($chargeKey), 'debit' => $event->supplier_charge_base, 'description' => "{$label} charge – ticket {$number}"];
            $lines[] = ['account' => AccountKeys::account('payables'), 'credit' => $event->supplier_charge_base, 'party' => $booking->supplier, 'description' => "{$label} charge – ticket {$number}"];
        }
        if (Money::compare($event->supplier_refund_base ?? '0', '0') > 0) {
            $lines[] = ['account' => AccountKeys::account('payables'), 'debit' => $event->supplier_refund_base, 'party' => $booking->supplier, 'description' => "Supplier refund – ticket {$number}"];
            $lines[] = ['account' => $this->costAccount($booking), 'credit' => $event->supplier_refund_base, 'description' => "Supplier refund – ticket {$number}"];
        }

        if (! $lines) {
            $event->forceFill(['financially_posted_at' => now()])->save(); // nothing to post on the supplier side

            return;
        }
        $entry = $this->gateway->submit('ticket_charge', VoucherType::Purchase, $event->created_at ?? now(), "{$label} – ticket {$number} ({$booking->reference})", $lines, $event, "ticket_event:{$event->id}");
        if ($entry instanceof \App\Domain\Accounting\Models\JournalEntry) {
            $event->forceFill(['financially_posted_at' => now(), 'journal_entry_id' => $entry->id])->save();
        } // otherwise stamped when the accountant approves it
    }

    private function costAccount(Booking $booking)
    {
        return AccountKeys::account($booking->type === BookingType::DummyTicket ? 'cost.dummy_ticket' : 'cost.flight');
    }

    private function authorize(): void
    {
        if (! auth()->user()?->can('accounting.journal')) {
            throw new AuthorizationException('You are not allowed to post tickets to accounts.');
        }
    }
}
