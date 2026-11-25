<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\SalesDocumentLine;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingEvent;
use App\Domain\TravelServices\ServiceTypes;

/**
 * Booking items of a customer that are not yet on a live invoice / debit note, in one currency.
 * Keys use BillingService::SOURCES aliases ("ticket:12").
 */
class BillableItems
{
    /** @return array<string, array{label:string, description:string, amount:string}> */
    public function forCustomer(int $customerId, string $currency): array
    {
        $billed = SalesDocumentLine::whereNotNull('source_type')
            ->whereHas('document', fn ($q) => $q->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
                ->whereNotIn('status', [DocumentStatus::Draft, DocumentStatus::Void]))
            ->get(['source_type', 'source_id'])
            ->map(fn ($l) => $l->source_type.':'.$l->source_id)->flip();

        $items = [];
        $add = function (string $alias, $model, string $description, string $amount) use (&$items, $billed) {
            if (isset($billed[$model->getMorphClass().':'.$model->getKey()]) || (float) $amount <= 0) {
                return;
            }
            $items["{$alias}:{$model->getKey()}"] = ['label' => "{$description} · {$amount}", 'description' => $description, 'amount' => $amount];
        };

        $tickets = Ticket::with(['booking', 'passenger', 'airline', 'segments.departureAirport', 'segments.arrivalAirport'])
            ->whereHas('booking', fn ($q) => $q->where('customer_id', $customerId))
            ->where('currency', $currency)->whereNotIn('status', [TicketStatus::Void, TicketStatus::Reissued])->get();
        foreach ($tickets as $t) {
            $add('ticket', $t, "Air ticket {$t->ticket_number} {$t->airline->iata_code} {$t->routing()} – {$t->passenger->ticketName()} ({$t->booking->reference})", $t->selling_price);
        }

        $events = TicketEvent::with('ticket.booking')->where('currency', $currency)->where('customer_charge', '>', 0)
            ->whereHas('ticket.booking', fn ($q) => $q->where('customer_id', $customerId))->get();
        foreach ($events as $e) {
            $add('ticket_event', $e, ucfirst(str_replace('_', ' ', $e->type->value))." charge – ticket {$e->ticket->ticket_number} ({$e->ticket->booking->reference})", $e->customer_charge);
        }

        $services = ServiceBooking::where('customer_id', $customerId)->where('currency', $currency)
            ->whereNotIn('status', [ServiceStatus::Pending])->get();
        foreach ($services as $s) {
            $add('service', $s, ServiceTypes::get($s->module)->label." {$s->reference} ({$s->service_date->format('d M Y')})", $s->selling_price);
        }

        $sEvents = ServiceBookingEvent::where('currency', $currency)->where('customer_charge', '>', 0)
            ->whereIn('service_booking_id', ServiceBooking::where('customer_id', $customerId)->select('id'))->get();
        foreach ($sEvents as $e) {
            $ref = ServiceBooking::find($e->service_booking_id)?->reference;
            $add('service_event', $e, ucfirst($e->type)." charge – {$ref}", $e->customer_charge);
        }

        return $items;
    }
}
