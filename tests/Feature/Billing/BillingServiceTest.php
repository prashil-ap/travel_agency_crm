<?php

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Exceptions\BillingRuleViolation;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\BillingSettings;
use App\Domain\Billing\Services\DocumentCalculator;
use App\Domain\Flights\Services\BookingService;
use App\Domain\Flights\Services\TicketService;
use App\Domain\MasterData\Models\Airline;
use App\Domain\MasterData\Models\Airport;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

function billingTenant(): Tenant
{
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $tenant = Tenant::factory()->create(['country_code' => 'OM']);
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($tenant);

    return $tenant->refresh();
}

function vat(): int
{
    return TaxRate::where('code', 'VAT5')->value('id');
}

function line(string $desc, string $price, string $qty = '1', string $discount = '0', ?int $tax = null, ?string $source = null): array
{
    return ['description' => $desc, 'unit_price' => $price, 'quantity' => $qty, 'discount_amount' => $discount, 'tax_rate_id' => $tax, 'source' => $source];
}

beforeEach(function () {
    $this->tenant = billingTenant();
    $this->accountant = staffWithRole($this->tenant, SystemRole::Accountant);
    $this->actingAs($this->accountant);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
    $this->billing = app(BillingService::class);
});

function invoice(array $lines, array $data = []): SalesDocument
{
    $svc = app(BillingService::class);

    return $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => test()->customer->id, ...$data], $lines));
}

describe('calculation', function () {
    it('computes lines with discount and VAT in OMR 3 decimals', function () {
        expect(DocumentCalculator::line('3', '33.333', '0.999', '5', 3))
            ->toBe(['gross' => '99.999', 'line_subtotal' => '99.000', 'tax_amount' => '4.950', 'line_total' => '103.950']);
        expect(DocumentCalculator::line('1', '10.555', '0', '5', 2)['line_total'])->toBe('11.09'); // 10.56 + 0.53
    });

    it('rejects invalid lines', function () {
        expect(fn () => DocumentCalculator::line('0', '1', '0', '0', 3))->toThrow(BillingRuleViolation::class);
        expect(fn () => DocumentCalculator::line('1', '10', '11', '0', 3))->toThrow(BillingRuleViolation::class);
        expect(fn () => DocumentCalculator::line('1', '-1', '0', '0', 3))->toThrow(BillingRuleViolation::class);
    });

    it('provisions Oman tax rates once', function () {
        expect(TaxRate::pluck('code')->all())->toEqualCanonicalizing(['VAT5', 'ZERO', 'EXEMPT'])
            ->and(TaxRate::where('is_default', true)->value('code'))->toBe('VAT5');
        app(TenantProvisioner::class)->provision($this->tenant);
        expect(TaxRate::count())->toBe(3);
    });
});

describe('invoices', function () {
    it('creates a draft with totals and no number, then issues with number, snapshots and lock', function () {
        app(BillingSettings::class)->update(['vat_number' => 'OM1100223344']);
        $draft = $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id, 'issue_date' => '2026-12-01'], [
            line('Air ticket MCT-DXB-MCT', '112.000', tax: vat()),
            line('Service fee', '5.000', tax: vat()),
        ]);
        expect($draft->number)->toBeNull()->and($draft->status)->toBe(DocumentStatus::Draft)
            ->and($draft->total)->toBe('122.850')->and($draft->tax_total)->toBe('5.850');

        $inv = $this->billing->issue($draft);
        expect($inv->number)->toBe('INV-00001')->and($inv->status)->toBe(DocumentStatus::Issued)
            ->and($inv->total_base)->toBe('122.850')
            ->and($inv->customer_snapshot['name'])->toBe($this->customer->name)
            ->and($inv->seller_snapshot['vat_number'])->toBe('OM1100223344')
            ->and($inv->outstanding())->toBe('122.850');

        // Original values preserved even if the customer changes later.
        $this->customer->update(['name' => 'Renamed LLC']);
        expect($inv->fresh()->customer_snapshot['name'])->not->toBe('Renamed LLC');

        expect(fn () => $this->billing->updateDraft($inv, ['notes' => 'x']))->toThrow(BillingRuleViolation::class);
        $inv->notes = 'tamper';
        expect(fn () => $inv->save())->toThrow(LogicException::class);
        expect(fn () => $inv->lines()->first()->update(['unit_price' => '1']))->toThrow(LogicException::class);
        expect(fn () => $this->billing->issue($inv))->toThrow(BillingRuleViolation::class);
    });

    it('uses customer payment terms or the default for the due date', function () {
        app(BillingSettings::class)->update(['default_due_days' => 7]);
        $a = $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id, 'issue_date' => '2026-12-01'], [line('x', '1')]);
        expect($a->due_date->toDateString())->toBe('2026-12-08');

        $this->customer->forceFill(['credit_enabled' => true, 'payment_terms_days' => 30])->save();
        $b = $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id, 'issue_date' => '2026-12-01'], [line('x', '1')]);
        expect($b->due_date->toDateString())->toBe('2026-12-31');
    });

    it('refuses empty invoices and requires the discount permission', function () {
        expect(fn () => invoice([]))->toThrow(BillingRuleViolation::class);

        $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
        actingInTenant($this->tenant);
        expect(fn () => invoice([line('x', '10', discount: '1')]))->toThrow(AuthorizationException::class);
        expect(invoice([line('x', '10')])->total)->toBe('10.000');
    });

    it('deletes drafts and voids unpaid invoices with a reason, never deleting numbered ones', function () {
        $draft = $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [line('x', '1')]);
        $this->billing->deleteDraft($draft);
        expect(SalesDocument::find($draft->id))->toBeNull();

        $inv = invoice([line('x', '10')]);
        expect(fn () => $this->billing->void($inv, ''))->toThrow(BillingRuleViolation::class);
        $this->billing->void($inv, 'Issued to wrong customer');
        expect($inv->fresh()->status)->toBe(DocumentStatus::Void)->and($inv->fresh()->outstanding())->toBe('0.000');
        expect(fn () => $inv->fresh()->delete())->toThrow(LogicException::class);
    });
});

describe('billing bookings', function () {
    beforeEach(function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::OrganisationAdmin));
        actingInTenant($this->tenant);
        $booking = app(BookingService::class)->create(['customer_id' => $this->customer->id]);
        $pax = app(BookingService::class)->addPassenger($booking, ['first_name' => 'A', 'last_name' => 'B']);
        $air = fn ($c) => Airport::where('iata_code', $c)->value('id');
        $wy = Airline::where('iata_code', 'WY')->value('id');
        $this->ticket = app(TicketService::class)->issue($booking, ['passenger_id' => $pax->id, 'airline_id' => $wy, 'ticket_number' => '9101111111111', 'purchase_cost' => '90', 'selling_price' => '112'],
            [['airline_id' => $wy, 'flight_number' => 'WY601', 'departure_airport_id' => $air('MCT'), 'arrival_airport_id' => $air('DXB'), 'departure_at' => '2027-01-10 08:00', 'arrival_at' => '2027-01-10 09:15']]);
    });

    it('bills a ticket once only', function () {
        $first = invoice([line('Ticket 9101111111111', '112', source: "ticket:{$this->ticket->id}")]);
        expect($first->lines->first()->source->is($this->ticket))->toBeTrue();

        expect(fn () => invoice([line('Again', '112', source: "ticket:{$this->ticket->id}")]))
            ->toThrow(BillingRuleViolation::class, 'already billed on INV-00001');

        $this->billing->void($first, 'Re-issue');
        expect(invoice([line('Again', '112', source: "ticket:{$this->ticket->id}")])->number)->toBe('INV-00002');
    });

    it('refuses booking lines of another customer', function () {
        $other = Customer::factory()->create();
        expect(fn () => $this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $other->id], [line('x', '1', source: "ticket:{$this->ticket->id}")]))
            ->toThrow(BillingRuleViolation::class, 'document customer');
    });
});

describe('payments', function () {
    it('records partial and split payments and updates status', function () {
        $inv = invoice([line('Holiday', '500')]);

        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '200', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '200']]);
        expect($inv->fresh()->status)->toBe(DocumentStatus::PartiallyPaid)->and($inv->fresh()->outstanding())->toBe('300.000');

        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '300', 'method' => 'card', 'reference' => 'AUTH77'], [['document_id' => $inv->id, 'amount' => '300']]);
        expect($inv->fresh()->status)->toBe(DocumentStatus::Paid);

        expect(Receipt::pluck('number')->all())->toBe(['RCT-00001', 'RCT-00002']);
    });

    it('splits one receipt across invoices and keeps the remainder as an advance', function () {
        $a = invoice([line('A', '100')]);
        $b = invoice([line('B', '50')]);

        $r = $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '200', 'method' => 'bank_transfer', 'reference' => 'TRX1'],
            [['document_id' => $a->id, 'amount' => '100'], ['document_id' => $b->id, 'amount' => '50']]);
        expect($a->fresh()->status)->toBe(DocumentStatus::Paid)->and($b->fresh()->status)->toBe(DocumentStatus::Paid)
            ->and($r->unallocated())->toBe('50.000');

        $c = invoice([line('C', '40')]);
        $this->billing->allocateExisting($r, $c, '40');
        expect($c->fresh()->status)->toBe(DocumentStatus::Paid)->and($r->fresh()->unallocated())->toBe('10.000');
    });

    it('guards allocations', function () {
        $inv = invoice([line('A', '100')]);
        $other = Customer::factory()->create();
        $otherInv = $this->billing->issue($this->billing->createDraft(DocumentType::Invoice, ['customer_id' => $other->id], [line('x', '10')]));

        expect(fn () => $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '50', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '60']]))
            ->toThrow(BillingRuleViolation::class, 'exceed');
        expect(fn () => $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '150', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '150']]))
            ->toThrow(BillingRuleViolation::class, 'outstanding');
        expect(fn () => $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '5', 'method' => 'cash'], [['document_id' => $otherInv->id, 'amount' => '5']]))
            ->toThrow(BillingRuleViolation::class, 'same customer');
        expect(fn () => $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '5', 'method' => 'cheque']))
            ->toThrow(BillingRuleViolation::class, 'cheque number');
        expect(Receipt::count())->toBe(0); // all rolled back
    });

    it('voids a receipt, releasing its allocations; receipts are otherwise immutable', function () {
        $inv = invoice([line('A', '100')]);
        $r = $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '100', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '100']]);
        expect(fn () => $this->billing->void($inv, 'x'))->toThrow(BillingRuleViolation::class, 'allocated');

        expect(fn () => $r->update(['amount' => '1']))->toThrow(LogicException::class);
        $this->billing->voidReceipt($r, 'Cheque bounced');
        expect($inv->fresh()->status)->toBe(DocumentStatus::Issued)->and($inv->fresh()->outstanding())->toBe('100.000');
    });

    it('requires the same currency', function () {
        app(\App\Domain\MasterData\Services\ExchangeRateService::class)->setRate('USD', '0.385', now()->subDay());
        $usd = invoice([line('USD service', '100')], ['currency' => 'USD']);
        expect($usd->total_base)->toBe('38.500');

        expect(fn () => $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '38.5', 'method' => 'cash', 'currency' => 'OMR'], [['document_id' => $usd->id, 'amount' => '38.5']]))
            ->toThrow(BillingRuleViolation::class, 'USD');
    });
});

describe('credit and debit notes', function () {
    it('applies a credit note to its invoice and caps credit at the invoice total', function () {
        $inv = invoice([line('Package', '300')]);
        $cn = $this->billing->issue($this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id], [line('Price adjustment', '50')]));

        expect($cn->number)->toBe('CN-00001')->and($inv->fresh()->outstanding())->toBe('250.000')
            ->and($inv->fresh()->status)->toBe(DocumentStatus::PartiallyPaid)->and($cn->fresh()->status)->toBe(DocumentStatus::Paid);

        $tooMuch = $this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id], [line('x', '260')]);
        expect(fn () => $this->billing->issue($tooMuch))->toThrow(BillingRuleViolation::class, 'exceed');
    });

    it('keeps credit beyond the outstanding amount as unapplied customer credit', function () {
        $inv = invoice([line('Package', '300')]);
        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '280', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '280']]);
        $cn = $this->billing->issue($this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id], [line('Refund part', '100')]));

        expect($inv->fresh()->status)->toBe(DocumentStatus::Paid)->and($cn->fresh()->unapplied())->toBe('80.000');
    });

    it('requires a related issued invoice for credit notes', function () {
        expect(fn () => $this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id], [line('x', '1')]))
            ->toThrow(BillingRuleViolation::class);
    });

    it('issues debit notes that can be paid like invoices', function () {
        $inv = invoice([line('Ticket', '100')]);
        $dn = $this->billing->issue($this->billing->createDraft(DocumentType::DebitNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id], [line('Reissue penalty', '15', tax: vat())]));

        expect($dn->number)->toBe('DN-00001')->and($dn->total)->toBe('15.750')->and($dn->outstanding())->toBe('15.750');
        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '15.75', 'method' => 'cash'], [['document_id' => $dn->id, 'amount' => '15.75']]);
        expect($dn->fresh()->status)->toBe(DocumentStatus::Paid);
    });

    it('voiding a credit note restores the invoice balance', function () {
        $inv = invoice([line('Package', '300')]);
        $cn = $this->billing->issue($this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $inv->id], [line('Adj', '50')]));
        $this->billing->void($cn, 'Raised in error');

        expect($inv->fresh()->outstanding())->toBe('300.000')->and($inv->fresh()->status)->toBe(DocumentStatus::Issued);
    });
});

describe('quotations', function () {
    it('sends, accepts and converts a quotation into a draft invoice', function () {
        $q = $this->billing->issue($this->billing->createDraft(DocumentType::Quotation, ['customer_id' => $this->customer->id, 'issue_date' => '2026-12-01'], [line('Georgia 7 nights', '650')]));
        expect($q->number)->toBe('QUO-00001')->and($q->status)->toBe(DocumentStatus::Sent)->and($q->valid_until->toDateString())->toBe('2026-12-15');

        $this->billing->markQuotation($q, DocumentStatus::Accepted);
        $inv = $this->billing->convertQuotation($q->fresh());

        expect($inv->status)->toBe(DocumentStatus::Draft)->and($inv->type)->toBe(DocumentType::Invoice)
            ->and($inv->total)->toBe('650.000')->and($inv->related_document_id)->toBe($q->id)
            ->and($q->fresh()->status)->toBe(DocumentStatus::Converted);
        expect(fn () => $this->billing->convertQuotation($q->fresh()))->toThrow(BillingRuleViolation::class);
    });
});

describe('statement and isolation', function () {
    it('builds a customer statement with opening and running balance', function () {
        $old = invoice([line('Old', '100')], ['issue_date' => '2026-10-01']);
        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '30', 'method' => 'cash', 'receipt_date' => '2026-10-05'], [['document_id' => $old->id, 'amount' => '30']]);
        $new = invoice([line('New', '200')], ['issue_date' => '2026-11-10']);
        $this->billing->issue($this->billing->createDraft(DocumentType::CreditNote, ['customer_id' => $this->customer->id, 'related_document_id' => $new->id, 'issue_date' => '2026-11-12'], [line('Adj', '20')]));
        $this->billing->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '50', 'method' => 'cash', 'receipt_date' => '2026-11-15'], [['document_id' => $new->id, 'amount' => '50']]);

        $s = $this->billing->statement($this->customer, 'OMR', '2026-11-01', '2026-11-30');
        expect($s['opening'])->toBe('70.000')
            ->and(array_column($s['lines'], 'balance'))->toBe(['270.000', '250.000', '200.000'])
            ->and($s['closing'])->toBe('200.000');
    });

    it('isolates documents per tenant and numbers per tenant', function () {
        $inv = invoice([line('A', '1')]);
        $other = billingTenant();
        $this->actingAs(staffWithRole($other, SystemRole::Accountant));
        actingInTenant($other);

        expect(SalesDocument::find($inv->id))->toBeNull();
        $c = Customer::factory()->create();
        $svc = app(BillingService::class);
        expect($svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $c->id], [line('x', '1')]))->number)->toBe('INV-00001');
    });

    it('is concurrency safe for numbering (row lock)', function () {
        // Numbers come from a locked per-tenant sequence; verify uniqueness across many issues.
        $numbers = collect(range(1, 8))->map(fn () => invoice([line('x', '1')])->number);
        expect($numbers->unique())->toHaveCount(8)
            ->and(DB::table('number_sequences')->where('key', 'invoice')->value('next_number'))->toBe(9);
    });
});
