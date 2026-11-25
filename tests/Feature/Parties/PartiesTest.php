<?php

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\CustomerContact;
use App\Domain\Parties\Models\Supplier;
use App\Domain\Parties\Models\Traveller;
use App\Domain\Parties\Services\CreditProfileService;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

function partiesTenant(array $modules = null): Tenant
{
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules($modules ?? Module::optional());
    $tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($tenant, $plan, BillingInterval::Monthly);

    return $tenant->refresh();
}

describe('numbering', function () {
    it('issues sequential per-tenant codes that never collide across tenants', function () {
        $a = partiesTenant();
        $b = partiesTenant();

        actingInTenant($a);
        $a1 = Customer::factory()->create();
        $a2 = Customer::factory()->create();
        actingInTenant($b);
        $b1 = Customer::factory()->create();
        $s1 = Supplier::factory()->create();

        expect([$a1->code, $a2->code, $b1->code, $s1->code])->toBe(['CUS-00001', 'CUS-00002', 'CUS-00001', 'SUP-00001']);
    });

    it('never hands out the same number twice, including after a rollback', function () {
        actingInTenant(partiesTenant());
        $numberer = app(DocumentNumberer::class);

        $numbers = [];
        foreach (range(1, 20) as $i) {
            $numbers[] = $numberer->next('customer');
        }
        expect(array_unique($numbers))->toHaveCount(20);

        try {
            DB::transaction(function () use ($numberer) {
                $numberer->next('customer');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        expect($numberer->next('customer'))->toBe('CUS-00021'); // rolled-back number is reused: gap-free
    });

    it('makes codes permanent', function () {
        actingInTenant(partiesTenant());
        $c = Customer::factory()->create();
        $c->code = 'HACK';

        expect(fn () => $c->save())->toThrow(LogicException::class);
    });
});

describe('isolation', function () {
    it('isolates customers, travellers and suppliers between tenants', function () {
        $a = partiesTenant();
        $b = partiesTenant();
        actingInTenant($a);
        $customer = Customer::factory()->create();
        $traveller = $customer->travellers()->create(['first_name' => 'Ali', 'last_name' => 'Said']);
        $supplier = Supplier::factory()->create();

        actingInTenant($b);
        expect(Customer::find($customer->id))->toBeNull()
            ->and(Traveller::find($traveller->id))->toBeNull()
            ->and(Supplier::find($supplier->id))->toBeNull();
    });

    it('cannot attach a traveller or contact to another tenant customer by id', function () {
        $a = partiesTenant();
        $b = partiesTenant();
        actingInTenant($a);
        $foreign = Customer::factory()->corporate()->create();

        actingInTenant($b);
        expect(fn () => Traveller::create(['customer_id' => $foreign->id, 'first_name' => 'X', 'last_name' => 'Y']))
            ->toThrow(LogicException::class, 'current tenant');
        expect(fn () => CustomerContact::create(['customer_id' => $foreign->id, 'name' => 'X']))
            ->toThrow(LogicException::class, 'current tenant');
    });

    it('blocks direct URL access to another tenant customer', function () {
        $a = partiesTenant();
        $b = partiesTenant();
        actingInTenant($a);
        $customer = Customer::factory()->create();
        $adminB = staffWithRole($b, SystemRole::OrganisationAdmin);

        $this->actingAs($adminB)->get("/app/{$b->slug}/customers/{$customer->id}")->assertNotFound();
        $this->actingAs($adminB)->get("/app/{$b->slug}/customers/{$customer->id}/edit")->assertNotFound();
    });
});

describe('sensitive data', function () {
    it('encrypts passport numbers and supplier bank details at rest', function () {
        actingInTenant(partiesTenant());
        $t = Customer::factory()->create()->travellers()->create(['first_name' => 'A', 'last_name' => 'B', 'passport_number' => 'P1234567']);
        $s = Supplier::factory()->create(['bank_details' => 'IBAN OM12 3456']);

        $rawPassport = DB::table('travellers')->where('id', $t->id)->value('passport_number');
        $rawBank = DB::table('suppliers')->where('id', $s->id)->value('bank_details');

        expect($rawPassport)->not->toContain('P1234567')->and($t->fresh()->passport_number)->toBe('P1234567')
            ->and($rawBank)->not->toContain('OM12')->and($s->fresh()->bank_details)->toBe('IBAN OM12 3456')
            ->and($t->maskedPassport())->toBe('****4567')
            ->and($t->toArray())->not->toHaveKey('passport_number');
    });
});

describe('credit profile', function () {
    beforeEach(function () {
        $this->tenant = partiesTenant();
        actingInTenant($this->tenant);
        $this->customer = Customer::factory()->corporate()->create();
    });

    it('cannot be set through normal mass assignment', function () {
        $this->customer->fill(['credit_limit' => '9999', 'credit_enabled' => true])->save();

        expect($this->customer->fresh()->credit_limit)->toBe('0.000')->and($this->customer->fresh()->credit_enabled)->toBeFalse();
    })->throws(Illuminate\Database\Eloquent\MassAssignmentException::class);

    it('lets accountants set terms with 3-decimal precision and audit', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Accountant));
        actingInTenant($this->tenant);

        app(CreditProfileService::class)->updateTerms($this->customer, ['credit_enabled' => true, 'credit_limit' => '1500.5', 'payment_terms_days' => 30]);

        $fresh = $this->customer->fresh();
        expect($fresh->credit_limit)->toBe('1500.500')->and($fresh->payment_terms_days)->toBe(30)->and($fresh->credit_enabled)->toBeTrue();
        $log = AuditLog::where('action', 'customer.credit_terms_changed')->first();
        expect($log->old_values['credit_limit'])->toBe('0.000')->and($log->new_values['credit_limit'])->toBe('1500.500');
    });

    it('refuses booking staff and refuses when the credit module is off', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::BookingStaff));
        actingInTenant($this->tenant);
        expect(fn () => app(CreditProfileService::class)->updateTerms($this->customer, ['credit_enabled' => true, 'credit_limit' => '10', 'payment_terms_days' => 0]))
            ->toThrow(AuthorizationException::class);

        $this->actingAs(staffWithRole($this->tenant, SystemRole::OrganisationAdmin));
        actingInTenant($this->tenant);
        app(ModuleAccess::class)->disable($this->tenant, Module::Credit);
        expect(fn () => app(CreditProfileService::class)->updateTerms($this->customer, ['credit_enabled' => true, 'credit_limit' => '10', 'payment_terms_days' => 0]))
            ->toThrow(AuthorizationException::class);
    });

    it('validates limits and terms', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Accountant));
        actingInTenant($this->tenant);

        expect(fn () => app(CreditProfileService::class)->updateTerms($this->customer, ['credit_enabled' => true, 'credit_limit' => '-1', 'payment_terms_days' => 0]))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => app(CreditProfileService::class)->updateTerms($this->customer, ['credit_enabled' => true, 'credit_limit' => '1', 'payment_terms_days' => 400]))
            ->toThrow(InvalidArgumentException::class);
    });

    it('places and releases holds with a reason', function () {
        $this->actingAs(staffWithRole($this->tenant, SystemRole::Accountant));
        actingInTenant($this->tenant);
        $svc = app(CreditProfileService::class);

        expect(fn () => $svc->hold($this->customer, CreditStatus::OnHold, ' '))->toThrow(InvalidArgumentException::class);
        $svc->hold($this->customer, CreditStatus::Blocked, 'Overdue 60 days');
        expect($this->customer->fresh()->credit_status)->toBe(CreditStatus::Blocked);

        $svc->release($this->customer);
        expect($this->customer->fresh()->credit_status)->toBe(CreditStatus::Active)
            ->and(AuditLog::whereIn('action', ['customer.credit_hold', 'customer.credit_released'])->count())->toBe(2);
    });
});

describe('permissions', function () {
    it('lets booking staff create customers but not delete them', function () {
        $tenant = partiesTenant();
        $staff = staffWithRole($tenant, SystemRole::BookingStaff);
        actingInTenant($tenant);
        $c = Customer::factory()->create();

        expect($staff->can('create', Customer::class))->toBeTrue()
            ->and($staff->can('update', $c))->toBeTrue()
            ->and($staff->can('delete', $c))->toBeFalse()
            ->and($staff->can('forceDelete', $c))->toBeFalse();
    });

    it('lets auditors only view', function () {
        $tenant = partiesTenant();
        $auditor = staffWithRole($tenant, SystemRole::Auditor);
        actingInTenant($tenant);
        $c = Customer::factory()->create();

        expect($auditor->can('view', $c))->toBeTrue()->and($auditor->can('update', $c))->toBeFalse()
            ->and($auditor->can('create', Supplier::class))->toBeFalse();
    });

    it('hides suppliers when the Suppliers module is not in the plan', function () {
        $tenant = partiesTenant([]);
        $admin = staffWithRole($tenant, SystemRole::OrganisationAdmin);

        $this->actingAs($admin)->get("/app/{$tenant->slug}/suppliers")->assertForbidden();
        $this->actingAs($admin)->get("/app/{$tenant->slug}/customers")->assertOk();
    });
});
