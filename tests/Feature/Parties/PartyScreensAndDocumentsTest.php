<?php

use App\Domain\Modules\Module;
use App\Domain\Parties\Enums\CustomerType;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Shared\Attachments\Attachment;
use App\Domain\Shared\Attachments\AttachmentService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Filament\App\Resources\Customers\Pages\CreateCustomer;
use App\Filament\App\Resources\Customers\Pages\ViewCustomer;
use App\Filament\App\Resources\Suppliers\Pages\CreateSupplier;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
});

function enterApp(Tenant $tenant, $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel('app');
    Filament::setTenant($tenant);
    actingInTenant($tenant);
}

it('creates individual and corporate customers from the form', function () {
    enterApp($this->tenant, $this->admin);

    Livewire::test(CreateCustomer::class)
        ->fillForm(['type' => 'corporate', 'name' => 'Petroleum Services LLC', 'cr_number' => '1234567', 'tax_number' => 'OM100', 'currency' => 'OMR', 'status' => 'active'])
        ->call('create')->assertHasNoFormErrors();

    $c = Customer::where('name', 'Petroleum Services LLC')->firstOrFail();
    expect($c->type)->toBe(CustomerType::Corporate)->and($c->code)->toBe('CUS-00001')->and($c->cr_number)->toBe('1234567');
});

it('renders list, view and edit pages', function () {
    enterApp($this->tenant, $this->admin);
    $c = Customer::factory()->corporate()->create();
    $s = Supplier::factory()->create();

    $this->get("/app/{$this->tenant->slug}/customers")->assertOk()->assertSee($c->name);
    $this->get("/app/{$this->tenant->slug}/customers/{$c->id}")->assertOk()->assertSee($c->code);
    $this->get("/app/{$this->tenant->slug}/customers/{$c->id}/edit")->assertOk();
    $this->get("/app/{$this->tenant->slug}/suppliers/{$s->id}")->assertOk()->assertSee($s->name);
});

it('creates a supplier from the form', function () {
    enterApp($this->tenant, $this->admin);

    Livewire::test(CreateSupplier::class)
        ->fillForm(['name' => 'Gulf Air Consolidator', 'type' => 'consolidator', 'currency' => 'OMR', 'status' => 'active', 'payment_terms_days' => 15])
        ->call('create')->assertHasNoFormErrors();

    expect(Supplier::where('name', 'Gulf Air Consolidator')->value('code'))->toBe('SUP-00001');
});

it('updates credit terms via the page action for permitted users only', function () {
    enterApp($this->tenant, $this->admin);
    $c = Customer::factory()->create();

    Livewire::test(ViewCustomer::class, ['record' => $c->id])
        ->callAction('creditTerms', data: ['credit_enabled' => true, 'credit_limit' => '500', 'payment_terms_days' => 15]);
    expect($c->fresh()->credit_limit)->toBe('500.000');

    enterApp($this->tenant, staffWithRole($this->tenant, SystemRole::BookingStaff));
    Livewire::test(ViewCustomer::class, ['record' => $c->id])->assertActionHidden('creditTerms');
});

describe('documents', function () {
    it('stores uploads privately under the tenant folder', function () {
        enterApp($this->tenant, $this->admin);
        $c = Customer::factory()->create();

        $a = app(AttachmentService::class)->attach($c, UploadedFile::fake()->create('passport.pdf', 120, 'application/pdf'), 'passport');

        expect($a->getRawOriginal('path'))->toStartWith("tenants/{$this->tenant->id}/customers/{$c->id}/")
            ->and(Storage::disk('local')->exists($a->getRawOriginal('path')))->toBeTrue()
            ->and($a->toArray())->not->toHaveKey('path');
    });

    it('rejects disallowed file types', function () {
        enterApp($this->tenant, $this->admin);
        $c = Customer::factory()->create();

        expect(fn () => app(AttachmentService::class)->attach($c, UploadedFile::fake()->create('x.php', 1, 'application/x-php')))
            ->toThrow(InvalidArgumentException::class);
    });

    it('downloads only with a valid signature, login, membership and permission', function () {
        enterApp($this->tenant, $this->admin);
        $c = Customer::factory()->create();
        $a = app(AttachmentService::class)->attach($c, UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'));
        $url = $a->downloadUrl();

        $this->actingAs($this->admin)->get($url)->assertOk()->assertHeader('content-disposition');

        // Unsigned / tampered
        $this->actingAs($this->admin)->get(route('attachments.download', $a->id))->assertForbidden();

        // Expired
        $this->travel(10)->minutes();
        $this->actingAs($this->admin)->get($url)->assertForbidden();
        $this->travelBack();
        $url = $a->downloadUrl();

        // Guest
        auth()->logout();
        $this->get($url)->assertNotFound();

        // Another tenant's admin with a valid link
        $other = Tenant::factory()->create();
        app(SubscriptionService::class)->activate($other, Plan::factory()->create(), BillingInterval::Monthly);
        $this->actingAs(staffWithRole($other->refresh(), SystemRole::OrganisationAdmin))->get($url)->assertNotFound();

        // Same tenant, no customers.view permission
        $this->actingAs(memberOf($this->tenant))->get($url)->assertNotFound();
    });

    it('soft deletes documents and audits uploads and removals', function () {
        enterApp($this->tenant, $this->admin);
        $c = Customer::factory()->create();
        $a = app(AttachmentService::class)->attach($c, UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'));

        app(AttachmentService::class)->remove($a);

        expect(Attachment::find($a->id))->toBeNull()
            ->and(Attachment::withTrashed()->find($a->id))->not->toBeNull()
            ->and(App\Domain\Audit\Models\AuditLog::whereIn('action', ['attachment.added', 'attachment.deleted'])->count())->toBe(2);
        $this->actingAs($this->admin)->get($a->downloadUrl())->assertNotFound();
    });
});
