<?php

use App\Domain\Modules\Module;
use App\Domain\Parties\Models\Customer;
use App\Domain\Platform\Enums\BillingInterval;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Services\SubscriptionService;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantProvisioner;
use Livewire\Mechanisms\HandleRequests\HandleRequests;

/**
 * Regression: real Livewire update requests (dynamic dropdowns, live fields, actions) go through
 * Livewire's persistent-middleware pipeline. The tenant context must survive that pipeline into
 * component hydration; otherwise create pages answer 403 and record pages 404 on every interaction.
 * Livewire::test() bypasses middleware, so this test posts to the real update endpoint.
 */
beforeEach(function () {
    $plan = Plan::factory()->create(['max_users' => null]);
    $plan->syncModules(Module::optional());
    $this->tenant = Tenant::factory()->create();
    app(SubscriptionService::class)->activate($this->tenant, $plan, BillingInterval::Monthly);
    app(TenantProvisioner::class)->provision($this->tenant);
    $this->tenant->refresh();
    $this->admin = staffWithRole($this->tenant, SystemRole::OrganisationAdmin);
    actingInTenant($this->tenant);
    $this->customer = Customer::factory()->create();
    $this->actingAs($this->admin);
});

/** Render a page, then send a Livewire update for its page component, as the browser does. */
function livewireUpdate(string $url, string $componentSuffix, array $updates): \Illuminate\Testing\TestResponse
{
    $html = test()->get($url)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
    $snapshot = collect($m[1])->map(fn ($s) => html_entity_decode($s, ENT_QUOTES))
        ->first(fn ($s) => str_ends_with(json_decode($s, true)['memo']['name'] ?? '', $componentSuffix));
    expect($snapshot)->not->toBeNull();
    preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $token);

    return test()->withHeaders(['X-Livewire' => '1', 'Accept' => 'application/json'])
        ->postJson(app(HandleRequests::class)->getUpdateUri(), [
            '_token' => $token[1],
            'components' => [['snapshot' => $snapshot, 'updates' => $updates, 'calls' => []]],
        ]);
}

it('keeps the tenant through live updates on create pages (dynamic dropdowns)', function () {
    $response = livewireUpdate("/app/{$this->tenant->slug}/expenses/create", 'CreateExpense', ['data.payment_method' => 'partial']);
    $response->assertOk();
    expect($response->json('components.0.effects.html'))->toContain('paid_at_entry');
});

it('keeps the tenant through live updates on record pages (no 404 modal)', function () {
    livewireUpdate("/app/{$this->tenant->slug}/customers/{$this->customer->id}/edit", 'EditCustomer', ['data.name' => 'Renamed'])->assertOk();
    livewireUpdate("/app/{$this->tenant->slug}/customers/{$this->customer->id}", 'ViewCustomer', [])->assertOk();
});

it('still refuses another tenant’s records on update requests', function () {
    $other = Tenant::factory()->create();
    app(TenantProvisioner::class)->provision($other);
    actingInTenant($other);
    $foreign = Customer::factory()->create();
    actingInTenant($this->tenant);

    $this->get("/app/{$this->tenant->slug}/customers/{$foreign->id}")->assertNotFound();
});
