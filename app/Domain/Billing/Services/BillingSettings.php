<?php

namespace App\Domain\Billing\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Tenancy\TenantContext;

/** Per-tenant billing settings stored in tenants.settings['billing']. */
class BillingSettings
{
    public const DEFAULTS = [
        'vat_number' => null,
        'cr_number' => null,
        'address' => null,
        'phone' => null,
        'email' => null,
        'default_due_days' => 0,
        'quotation_valid_days' => 14,
        'invoice_terms' => null,
        'invoice_footer' => null,
    ];

    public function __construct(private TenantContext $context, private AuditLogger $audit) {}

    public function all(): array
    {
        return array_merge(self::DEFAULTS, $this->context->getOrFail()->settings['billing'] ?? []);
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    public function update(array $values): void
    {
        $tenant = $this->context->getOrFail();
        $before = $this->all();
        $new = array_merge($before, array_intersect_key($values, self::DEFAULTS));
        $new['default_due_days'] = max(0, min(365, (int) $new['default_due_days']));
        $new['quotation_valid_days'] = max(1, min(365, (int) $new['quotation_valid_days']));

        $settings = $tenant->settings ?? [];
        $settings['billing'] = $new;
        $tenant->forceFill(['settings' => $settings])->save();

        $changed = array_keys(array_filter($new, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        if ($changed) {
            $this->audit->log('settings.billing_updated', $tenant, array_intersect_key($before, array_flip($changed)), array_intersect_key($new, array_flip($changed)));
        }
    }

    /** Seller details printed on documents (snapshotted at issue). */
    public function sellerSnapshot(): array
    {
        $tenant = $this->context->getOrFail();
        $s = $this->all();

        return [
            'name' => $tenant->legal_name ?: $tenant->name,
            'trading_name' => $tenant->name,
            'vat_number' => $s['vat_number'], 'cr_number' => $s['cr_number'],
            'address' => $s['address'], 'phone' => $s['phone'], 'email' => $s['email'],
        ];
    }
}
