<?php

namespace App\Domain\Platform\Enums;

/**
 * Platform (SaaS operator) roles. None of these grant access to tenant business/financial data.
 */
enum PlatformRole: string
{
    use \App\Support\TranslatedLabel;

    case SuperAdmin = 'super_admin';
    case SupportAdmin = 'support_admin';
    case SubscriptionAdmin = 'subscription_admin';

    /** @return list<string> */
    public function abilities(): array
    {
        return match ($this) {
            self::SuperAdmin => ['*'],
            self::SubscriptionAdmin => [
                'tenants.view', 'plans.view', 'plans.manage', 'subscriptions.view',
                'subscriptions.manage', 'payments.record', 'audit.view', 'dashboard.view',
            ],
            self::SupportAdmin => [
                'tenants.view', 'plans.view', 'subscriptions.view', 'audit.view', 'dashboard.view',
            ],
        };
    }

    public function allows(string $ability): bool
    {
        $abilities = $this->abilities();

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    public function englishLabel(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::SupportAdmin => 'Platform Support Admin',
            self::SubscriptionAdmin => 'Subscription Administrator',
        };
    }
}
