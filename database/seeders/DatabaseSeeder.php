<?php

namespace Database\Seeders;

use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * LOCAL DEVELOPMENT DATA ONLY. Refuses to run in production.
     * Dev logins (password for all: "password"):
     *   platform@example.test  -> /platform  (platform admin, no tenant access)
     *   owner@alpha.test       -> /app/alpha-travel
     *   owner@beta.test        -> /app/beta-tours
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DatabaseSeeder dev data must not run in production.');

            return;
        }

        $admin = User::updateOrCreate(['email' => 'platform@example.test'], ['name' => 'Platform Admin', 'password' => 'password']);
        $admin->forceFill(['is_platform_admin' => true])->save();

        foreach ([['Alpha Travel', 'alpha-travel', 'owner@alpha.test'], ['Beta Tours', 'beta-tours', 'owner@beta.test']] as [$name, $slug, $email]) {
            $tenant = Tenant::updateOrCreate(['slug' => $slug], ['name' => $name]);
            $owner = User::updateOrCreate(['email' => $email], ['name' => "$name Owner", 'password' => 'password']);
            $tenant->users()->syncWithoutDetaching([$owner->id => ['is_active' => true, 'is_owner' => true]]);
        }
    }
}
