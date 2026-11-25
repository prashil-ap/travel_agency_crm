<?php

namespace App\Domain\MasterData;

use App\Domain\MasterData\Models\ServiceCategory;
use App\Domain\Modules\Module;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

/** Creates the default sellable service categories for a tenant (idempotent, never overwrites edits). */
class ServiceCategoryProvisioner
{
    /** [code, name, module|null] */
    public const DEFAULTS = [
        ['flight_ticket', 'Flight ticket', Module::Flights],
        ['dummy_ticket', 'Dummy ticket / flight reservation', Module::Flights],
        ['ticket_change', 'Ticket reissue / date change', Module::Flights],
        ['ticket_cancellation', 'Ticket cancellation charge', Module::Flights],
        ['hotel', 'Hotel booking', Module::Hotels],
        ['visa', 'Visa service', Module::Visas],
        ['tour', 'Tour package', Module::Tours],
        ['holiday', 'Holiday package', Module::Holidays],
        ['insurance', 'Travel insurance', Module::Insurance],
        ['transport', 'Transfer / transport', Module::Transport],
        ['service_fee', 'Service fee', null],
        ['other', 'Other service', null],
    ];

    public function __construct(private TenantContext $context) {}

    public function provision(Tenant $tenant): void
    {
        $this->context->run($tenant, function () {
            foreach (self::DEFAULTS as $i => [$code, $name, $module]) {
                $category = ServiceCategory::firstOrNew(['code' => $code]);
                if (! $category->exists) {
                    $category->fill(['name' => $name, 'module' => $module, 'sort_order' => ($i + 1) * 10]);
                    $category->is_system = true;
                    $category->save();
                }
            }
        });
    }
}
