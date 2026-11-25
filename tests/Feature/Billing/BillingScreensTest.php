<?php

use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Billing\Models\TaxRate;
use App\Domain\Billing\Services\BillableItems;
use App\Domain\Billing\Services\BillingService;
use App\Domain\Billing\Services\DocumentPdf;
use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Services\ServiceBookingService;
use App\Filament\App\Pages\BillingSettingsPage;
use App\Filament\App\Pages\CustomerStatement;
use App\Filament\App\Resources\Invoices\Pages\CreateInvoice;
use App\Filament\App\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\App\Resources\Receipts\Pages\CreateReceipt;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create(['country_code' => 'OM']);
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);

    $this->actingAs($this->admin);
    Filament::setCurrentPanel('app');
    Filament::setTenant($this->tenant);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
});

it('opens all billing screens', function (string $path) {
    $this->get("/app/{$this->tenant->slug}/{$path}")->assertOk();
})->with(['quotations', 'invoices', 'invoices/create', 'receipts', 'receipts/create', 'credit-notes', 'debit-notes', 'billing/statement', 'tax-rates', 'settings/billing']);

it('creates an invoice draft with booking items and manual lines, then issues it', function () {
    $service = app(ServiceBookingService::class)->create(Module::Hotels,
        ['customer_id' => $this->customer->id, 'service_date' => '2027-01-10', 'end_date' => '2027-01-12', 'purchase_cost' => '80', 'selling_price' => '100'],
        ['hotel_name' => 'H', 'city' => 'Muscat', 'rooms' => 1, 'adults' => 1]);
    app(ServiceBookingService::class)->changeStatus($service, ServiceStatus::Confirmed);
    $key = array_key_first(app(BillableItems::class)->forCustomer($this->customer->id, 'OMR'));
    expect($key)->toBe("service:{$service->id}");

    Livewire::test(CreateInvoice::class)
        ->fillForm([
            'customer_id' => $this->customer->id, 'currency' => 'OMR', 'issue_date' => now()->toDateString(),
            'booking_items' => [$key],
            'lines' => [['description' => 'Service fee', 'quantity' => 1, 'unit_price' => '5', 'discount_amount' => '0', 'tax_rate_id' => TaxRate::where('code', 'VAT5')->value('id')]],
        ])
        ->call('create')->assertHasNoFormErrors();

    $inv = SalesDocument::firstOrFail();
    expect($inv->lines)->toHaveCount(2)->and($inv->total)->toBe('105.250');

    Livewire::test(ViewInvoice::class, ['record' => $inv->id])->callAction('issue')->assertNotified();
    expect($inv->fresh()->number)->toBe('INV-00001');

    // The hotel is no longer offered for billing.
    expect(app(BillableItems::class)->forCustomer($this->customer->id, 'OMR'))->not->toHaveKey($key);
});

it('records a partial payment and a credit note from the invoice page', function () {
    $svc = app(BillingService::class);
    $inv = $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'Package', 'quantity' => 1, 'unit_price' => '300']]));

    Livewire::test(ViewInvoice::class, ['record' => $inv->id])
        ->callAction('recordPayment', data: ['amount' => '100', 'receipt_date' => now()->toDateString(), 'method' => 'cash']);
    expect($inv->fresh()->status)->toBe(DocumentStatus::PartiallyPaid);

    Livewire::test(ViewInvoice::class, ['record' => $inv->id])
        ->callAction('creditNote', data: ['lines' => [['description' => 'Goodwill', 'quantity' => 1, 'unit_price' => '20', 'discount_amount' => '0', 'tax_rate_id' => null]], 'notes' => 'Delay compensation']);
    expect($inv->fresh()->outstanding())->toBe('180.000');
});

it('records a split receipt from the receipts form', function () {
    $svc = app(BillingService::class);
    $a = $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'A', 'quantity' => 1, 'unit_price' => '60']]));
    $b = $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'B', 'quantity' => 1, 'unit_price' => '40']]));

    Livewire::test(CreateReceipt::class)
        ->fillForm([
            'customer_id' => $this->customer->id, 'receipt_date' => now()->toDateString(), 'currency' => 'OMR', 'amount' => '100',
            'method' => 'bank_transfer', 'reference' => 'BM-4455',
            'allocations' => [['document_id' => $a->id, 'amount' => '60'], ['document_id' => $b->id, 'amount' => '40']],
        ])
        ->call('create')->assertHasNoFormErrors();

    expect($a->fresh()->status)->toBe(DocumentStatus::Paid)->and($b->fresh()->status)->toBe(DocumentStatus::Paid)
        ->and(Receipt::first()->number)->toBe('RCT-00001');
});

it('renders invoice and receipt PDFs, including Arabic text', function () {
    $svc = app(BillingService::class);
    $this->customer->update(['name' => 'شركة المسافر للسياحة']);
    $inv = $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'تذكرة طيران مسقط - دبي', 'quantity' => 1, 'unit_price' => '50', 'tax_rate_id' => TaxRate::where('code', 'VAT5')->value('id')]]));
    $r = $svc->recordReceipt(['customer_id' => $this->customer->id, 'amount' => '52.5', 'method' => 'cash'], [['document_id' => $inv->id, 'amount' => '52.5']]);

    $pdf = app(DocumentPdf::class)->forDocument($inv->fresh());
    expect(substr($pdf, 0, 5))->toBe('%PDF-')->and(strlen($pdf))->toBeGreaterThan(5000);
    expect(substr(app(DocumentPdf::class)->forReceipt($r), 0, 5))->toBe('%PDF-');

    Livewire::test(ViewInvoice::class, ['record' => $inv->id])->callAction('pdf')->assertFileDownloaded('INV-00001.pdf');
});

it('shows the customer statement', function () {
    $svc = app(BillingService::class);
    $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'A', 'quantity' => 1, 'unit_price' => '75']]));

    Livewire::test(CustomerStatement::class)
        ->fillForm(['customer_id' => $this->customer->id, 'currency' => 'OMR', 'from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()])
        ->call('run')
        ->assertSee('INV-00001')->assertSee('75.000');
});

it('saves billing settings and only lets numbering move forward', function () {
    Livewire::test(BillingSettingsPage::class)
        ->fillForm(['billing.vat_number' => 'OM1234567890', 'numbering.invoice.prefix' => 'ALP-INV-', 'numbering.invoice.padding' => 6, 'numbering.invoice.next_number' => 1001])
        ->call('save')->assertNotified('Settings saved');

    $svc = app(BillingService::class);
    $inv = $svc->issue($svc->createDraft(DocumentType::Invoice, ['customer_id' => $this->customer->id], [['description' => 'A', 'quantity' => 1, 'unit_price' => '1']]));
    expect($inv->number)->toBe('ALP-INV-001001')->and($inv->seller_snapshot['vat_number'])->toBe('OM1234567890');

    expect(fn () => app(DocumentNumberer::class)->configure('invoice', 'X-', 5, 5))->toThrow(InvalidArgumentException::class, 'cannot be lower');
});

it('restricts billing screens by permission', function () {
    $booking = staffWithRole($this->tenant, SystemRole::BookingStaff);
    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/invoices")->assertOk();
    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/receipts/create")->assertForbidden();
    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/settings/billing")->assertForbidden();
    $this->actingAs($booking)->get("/app/{$this->tenant->slug}/credit-notes/create")->assertForbidden();

    $cashier = staffWithRole($this->tenant, SystemRole::Cashier);
    $this->actingAs($cashier)->get("/app/{$this->tenant->slug}/receipts/create")->assertOk();
    $this->actingAs($cashier)->get("/app/{$this->tenant->slug}/invoices/create")->assertForbidden();
});
