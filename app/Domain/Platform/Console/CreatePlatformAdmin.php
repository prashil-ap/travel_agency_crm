<?php

namespace App\Domain\Platform\Console;

use App\Domain\Platform\Enums\PlatformRole;
use App\Domain\Platform\Services\PlatformAudit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Creates (or promotes) a platform administrator — the bootstrap step for a fresh production
 * install, where the demo seeder must not be used. The password is asked interactively (hidden),
 * never passed on the command line or stored in shell history.
 */
class CreatePlatformAdmin extends Command
{
    protected $signature = 'platform:create-admin {email} {--name=Platform Admin} {--role=super_admin : super_admin | support_admin | subscription_admin}';

    protected $description = 'Create or promote a platform administrator (password asked interactively)';

    public function handle(): int
    {
        $email = strtolower(trim($this->argument('email')));
        $role = PlatformRole::tryFrom($this->option('role'));
        if (! $role || Validator::make(['email' => $email], ['email' => 'required|email'])->fails()) {
            $this->error('Give a valid email and one of: '.implode(', ', array_column(PlatformRole::cases(), 'value')).'.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();
        if ($user) {
            if (! $this->confirm("{$email} exists. Grant the {$role->value} platform role?", true)) {
                return self::FAILURE;
            }
        } else {
            $password = (string) $this->secret('Password (min 12 characters)');
            if (strlen($password) < 12 || $password !== (string) $this->secret('Repeat password')) {
                $this->error('Passwords must match and be at least 12 characters.');

                return self::FAILURE;
            }
            $user = new User(['name' => $this->option('name'), 'email' => $email, 'password' => $password]);
        }

        $user->forceFill(['platform_role' => $role, 'is_active' => true])->save();
        app(PlatformAudit::class)->log('platform.admin_granted', $user, properties: ['role' => $role->value, 'via' => 'console']);
        $this->info("{$email} is now a platform {$role->value}. Sign in at ".rtrim(config('app.url'), '/').'/platform');

        return self::SUCCESS;
    }
}
