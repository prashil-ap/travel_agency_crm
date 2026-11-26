<?php

namespace App\Domain\Notifications\Console;

use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Notifications\FinancialAlerts;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Throwable;

/** Daily in-app reminders: customer payments due soon / overdue, supplier bills due. Safe to re-run. */
class RunFinancialChecks extends Command
{
    protected $signature = 'notifications:financial-checks';

    protected $description = 'Send in-app reminders for payments due soon, overdue invoices and supplier bills due (deduplicated)';

    public function handle(TenantContext $context, ModuleAccess $modules, FinancialAlerts $alerts): int
    {
        $total = 0;
        foreach (Tenant::where('status', 'active')->cursor() as $tenant) {
            if (! $modules->enabled(Module::Invoicing, $tenant)) {
                continue;
            }
            try {
                $total += $context->run($tenant, fn () => $alerts->scheduledChecks());
            } catch (Throwable $e) {
                report($e); // one organisation's failure must not stop the others
            }
        }
        $this->info("Sent {$total} notification(s).");

        return self::SUCCESS;
    }
}
