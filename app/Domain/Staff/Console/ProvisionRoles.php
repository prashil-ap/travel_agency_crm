<?php

namespace App\Domain\Staff\Console;

use App\Domain\Staff\RoleProvisioner;
use App\Domain\Staff\SystemRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;

/**
 * Sync the permission catalogue and create any missing default roles. Run after deploys that
 * add permissions. Owners without any role receive Organisation Admin (one-time bootstrap).
 */
class ProvisionRoles extends Command
{
    protected $signature = 'tenants:provision {tenant? : Tenant slug (default: all tenants)}';

    protected $aliases = ['staff:provision-roles'];

    protected $description = 'Sync permissions and provision default roles for tenants';

    public function handle(RoleProvisioner $provisioner, TenantContext $context): int
    {
        $provisioner->syncPermissions();

        $tenants = $this->argument('tenant')
            ? Tenant::where('slug', $this->argument('tenant'))->get()
            : Tenant::all();

        foreach ($tenants as $tenant) {
            app(\App\Domain\Tenancy\TenantProvisioner::class)->provision($tenant);

            $context->run($tenant, function () use ($tenant, $provisioner) {
                $admin = $provisioner->role($tenant, SystemRole::OrganisationAdmin);
                foreach ($tenant->users()->wherePivot('is_owner', true)->get() as $owner) {
                    if ($owner->roles()->doesntExist()) {
                        $owner->assignRole($admin);
                        $this->line("  {$tenant->slug}: {$owner->email} -> Organisation Admin");
                    }
                }
            });

            $this->info("Provisioned {$tenant->slug}");
        }

        return self::SUCCESS;
    }
}
