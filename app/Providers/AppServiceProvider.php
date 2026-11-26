<?php

namespace App\Providers;

use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\PlatformAuditLog;
use App\Domain\Platform\Policies\PlanPolicy;
use App\Domain\Platform\Policies\PlatformAuditLogPolicy;
use App\Domain\Platform\Policies\TenantPolicy;
use App\Domain\Staff\PermissionRegistry;
use App\Domain\Staff\TenantPermissions;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped: reset per request and per queued job (Octane/queue safe).
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(TenantPermissions::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Layout: resource forms are a 2-column grid, so a section card without an explicit span
        // took half the page and its fields wrapped into slivers. Containers now span the full
        // width by default; layouts that place cards side by side set columnSpan() explicitly,
        // which runs after this default and still wins.
        foreach ([\Filament\Schemas\Components\Section::class, \Filament\Schemas\Components\Fieldset::class, \Filament\Schemas\Components\Tabs::class] as $container) {
            $container::configureUsing(fn ($component) => $component->columnSpanFull());
        }

        // Localisation: English labels are translation keys (lang/ar.json). Strings without an
        // Arabic entry simply stay in English.
        \Filament\Forms\Components\Field::configureUsing(fn ($c) => $c->translateLabel());
        \Filament\Infolists\Components\Entry::configureUsing(fn ($c) => $c->translateLabel());
        \Filament\Tables\Columns\Column::configureUsing(fn ($c) => $c->translateLabel());
        \Filament\Actions\Action::configureUsing(fn ($c) => $c->translateLabel());
        \Filament\Schemas\Components\Section::configureUsing(function ($section) {
            $heading = $section->getHeading();
            if (is_string($heading) && $heading !== '') {
                $section->heading(__($heading));
            }
        });

        // Tenant isolation is owned by TenantContext + BelongsToTenant. Filament's own resource
        // tenancy would (a) add a second, redundant scope and (b) overwrite tenant_id on ANY model
        // created while a panel tenant is set, even code deliberately running for another tenant.
        \Filament\Resources\Resource::scopeToTenant(false);

        // Level-3 tenant permissions (module-aware). Only catalogue abilities are answered here;
        // everything else falls through to policies.
        Gate::before(function ($user, string $ability) {
            return $user instanceof User && PermissionRegistry::exists($ability)
                ? app(TenantPermissions::class)->allows($user, $ability)
                : null;
        });

        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Plan::class, PlanPolicy::class);
        Gate::policy(PlatformAuditLog::class, PlatformAuditLogPolicy::class);

        // Tenant business records
        Gate::policy(\App\Domain\Accounting\Models\PostingRequest::class, \App\Domain\Accounting\Policies\PostingRequestPolicy::class);
        Gate::policy(\App\Domain\Payables\Models\SupplierBill::class, \App\Domain\Payables\Policies\SupplierBillPolicy::class);
        Gate::policy(\App\Domain\Payables\Models\SupplierPayment::class, \App\Domain\Payables\Policies\SupplierPaymentPolicy::class);
        Gate::policy(\App\Domain\Expenses\Models\Expense::class, \App\Domain\Expenses\Policies\ExpensePolicy::class);
        Gate::policy(\App\Domain\Expenses\Models\ExpenseCategory::class, \App\Domain\Expenses\Policies\ExpenseCategoryPolicy::class);
        Gate::policy(\App\Domain\Expenses\Models\RecurringExpense::class, \App\Domain\Expenses\Policies\RecurringExpensePolicy::class);
        Gate::policy(\App\Domain\Parties\Models\Customer::class, \App\Domain\Parties\Policies\CustomerPolicy::class);
        Gate::policy(\App\Domain\Parties\Models\CustomerContact::class, \App\Domain\Parties\Policies\CustomerPolicy::class);
        Gate::policy(\App\Domain\Parties\Models\Traveller::class, \App\Domain\Parties\Policies\CustomerPolicy::class);
        Gate::policy(\App\Domain\Parties\Models\Supplier::class, \App\Domain\Parties\Policies\SupplierPolicy::class);
        Gate::policy(\App\Domain\Shared\Attachments\Attachment::class, \App\Domain\Shared\Attachments\AttachmentPolicy::class);
        Gate::policy(\App\Domain\MasterData\Models\Airline::class, \App\Domain\MasterData\Policies\CataloguePolicy::class);
        Gate::policy(\App\Domain\MasterData\Models\Airport::class, \App\Domain\MasterData\Policies\CataloguePolicy::class);
        Gate::policy(\App\Domain\MasterData\Models\ServiceCategory::class, \App\Domain\MasterData\Policies\ServiceCategoryPolicy::class);
        Gate::policy(\App\Domain\MasterData\Models\ExchangeRate::class, \App\Domain\MasterData\Policies\ExchangeRatePolicy::class);
        foreach ([\App\Domain\Flights\Models\Booking::class, \App\Domain\Flights\Models\BookingPassenger::class, \App\Domain\Flights\Models\Ticket::class, \App\Domain\Flights\Models\TicketSegment::class] as $flightModel) {
            Gate::policy($flightModel, \App\Domain\Flights\Policies\BookingPolicy::class);
        }
        Gate::policy(\App\Domain\TravelServices\Models\ServiceBooking::class, \App\Domain\TravelServices\Policies\ServiceBookingPolicy::class);
        Gate::policy(\App\Domain\TravelServices\Models\ServiceBookingGuest::class, \App\Domain\TravelServices\Policies\ServiceBookingPolicy::class);
        Gate::policy(\App\Domain\Billing\Models\SalesDocument::class, \App\Domain\Billing\Policies\BillingPolicy::class);
        Gate::policy(\App\Domain\Billing\Models\Receipt::class, \App\Domain\Billing\Policies\ReceiptPolicy::class);
        Gate::policy(\App\Domain\Billing\Models\TaxRate::class, \App\Domain\Billing\Policies\TaxRatePolicy::class);
        foreach ([\App\Domain\Accounting\Models\Account::class, \App\Domain\Accounting\Models\JournalEntry::class, \App\Domain\Accounting\Models\FiscalYear::class, \App\Domain\Accounting\Models\AccountingPeriod::class] as $accountingModel) {
            Gate::policy($accountingModel, \App\Domain\Accounting\Policies\AccountingPolicy::class);
        }

        if ($this->app->runningUnitTests()) {
            $this->loadMigrationsFrom(base_path('tests/Fixtures/migrations'));
        }

        // $table->tenant(); — standard tenant FK for tenant-owned tables. restrictOnDelete:
        // a tenant with financial history can never be hard-deleted by cascade.
        // Composite unique keys must lead with tenant_id, e.g. $table->unique(['tenant_id', 'code']).
        Blueprint::macro('tenant', function () {
            /** @var Blueprint $this */
            return $this->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
        });
    }
}
