<?php

namespace App\Domain\Accounting\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;
use InvalidArgumentException;

/** Per-tenant accounting settings stored in tenants.settings['accounting']. */
class AccountingSettings
{
    public const DEFAULTS = [
        // Financial entries wait for a second person's approval before they reach the ledger.
        'require_verification' => true,
        // Upper bounds (days overdue) of the ageing buckets after "Not due"; the last bucket is "above".
        'ageing_buckets' => [7, 15, 30],
    ];

    public function __construct(private TenantContext $context, private AuditLogger $audit) {}

    public function all(): array
    {
        return array_merge(self::DEFAULTS, $this->context->getOrFail()->settings['accounting'] ?? []);
    }

    public function requiresVerification(): bool
    {
        return (bool) $this->all()['require_verification'];
    }

    /** @return list<int> strictly increasing, positive */
    public function ageingBuckets(): array
    {
        return array_values(array_map('intval', $this->all()['ageing_buckets']));
    }

    public function update(array $values): void
    {
        $new = array_merge($this->all(), array_intersect_key($values, self::DEFAULTS));
        $new['require_verification'] = (bool) $new['require_verification'];
        $buckets = array_values(array_map('intval', array_filter((array) $new['ageing_buckets'], fn ($v) => $v !== null && $v !== '')));
        if (count($buckets) < 1 || count($buckets) > 6) {
            throw new InvalidArgumentException('Use between 1 and 6 ageing thresholds.');
        }
        foreach ($buckets as $i => $b) {
            if ($b < 1 || ($i > 0 && $b <= $buckets[$i - 1])) {
                throw new InvalidArgumentException('Ageing thresholds must be positive and increasing (e.g. 7, 15, 30).');
            }
        }
        $new['ageing_buckets'] = $buckets;

        $tenant = $this->context->getOrFail();
        $before = $this->all();
        $settings = $tenant->settings ?? [];
        $settings['accounting'] = $new;
        $tenant->forceFill(['settings' => $settings])->save();
        if ($before != $new) {
            $this->audit->log('settings.accounting_updated', $tenant, $before, $new);
        }
    }
}
