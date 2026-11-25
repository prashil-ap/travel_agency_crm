<?php

namespace App\Domain\Modules;

use App\Domain\Audit\AuditLogger;
use App\Domain\Modules\Exceptions\ModuleChangeNotAllowed;
use App\Domain\Modules\Models\TenantModule;
use App\Domain\Platform\Models\Plan;
use App\Domain\Platform\Models\Subscription;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Central entitlement service.
 *   Level 1 (platform): is the module in the tenant's current plan?      -> entitled()
 *   Level 2 (organisation): has the organisation switched it on?        -> setting
 *   Effective: core OR (entitled AND switched on AND all dependencies effective) -> enabled()
 * Level 3 (staff permissions) is applied on top of this by policies (Phase 4).
 *
 * Disabling never touches business data; re-enabling restores access to everything.
 */
class ModuleAccess
{
    private const TTL = 600;

    public function __construct(private TenantContext $context, private AuditLogger $audit) {}

    public function entitled(Module $module, ?Tenant $tenant = null): bool
    {
        return $module->isCore() || in_array($module->value, $this->state($tenant)['entitled'], true);
    }

    public function enabled(Module $module, ?Tenant $tenant = null): bool
    {
        $tenant ??= $this->context->get();

        return $tenant !== null && in_array($module->value, $this->state($tenant)['enabled'], true);
    }

    /** @return list<Module> */
    public function enabledModules(?Tenant $tenant = null): array
    {
        return array_map(fn ($k) => Module::from($k), $this->state($tenant)['enabled']);
    }

    /**
     * Full status table for settings screens.
     *
     * @return list<array{module:Module, core:bool, entitled:bool, switched_on:bool, enabled:bool, missing_dependencies:list<Module>}>
     */
    public function overview(?Tenant $tenant = null): array
    {
        $state = $this->state($tenant);

        return array_map(function (Module $m) use ($state) {
            $entitled = $m->isCore() || in_array($m->value, $state['entitled'], true);

            return [
                'module' => $m,
                'core' => $m->isCore(),
                'entitled' => $entitled,
                'switched_on' => $m->isCore() || ($state['settings'][$m->value] ?? true),
                'enabled' => in_array($m->value, $state['enabled'], true),
                'missing_dependencies' => array_values(array_filter(
                    $m->dependencies(), fn (Module $d) => ! in_array($d->value, $state['enabled'], true),
                )),
            ];
        }, Module::cases());
    }

    public function enable(Tenant $tenant, Module $module): void
    {
        if ($module->isCore()) {
            return;
        }
        if (! $this->entitled($module, $tenant)) {
            throw new ModuleChangeNotAllowed("{$module->label()} is not included in your subscription plan.");
        }
        $missing = array_filter($module->dependencies(), fn (Module $d) => ! $this->enabled($d, $tenant));
        if ($missing) {
            throw new ModuleChangeNotAllowed("Enable ".implode(', ', array_map(fn ($d) => $d->label(), $missing))." first.");
        }

        $this->setSwitch($tenant, $module, true);
    }

    public function disable(Tenant $tenant, Module $module): void
    {
        if ($module->isCore()) {
            throw new ModuleChangeNotAllowed("{$module->label()} is a core module and cannot be disabled.");
        }
        $dependents = array_filter($module->dependents(), fn (Module $d) => $this->enabled($d, $tenant));
        if ($dependents) {
            throw new ModuleChangeNotAllowed("Disable ".implode(', ', array_map(fn ($d) => $d->label(), $dependents))." first; they depend on {$module->label()}.");
        }

        $this->setSwitch($tenant, $module, false);
    }

    public function flush(Tenant|int $tenant): void
    {
        Cache::forget($this->cacheKey($tenant instanceof Tenant ? $tenant->getKey() : $tenant));
    }

    public function flushPlan(Plan $plan): void
    {
        Subscription::where('plan_id', $plan->id)->where('is_current', true)
            ->pluck('tenant_id')->each(fn ($id) => $this->flush($id));
    }

    private function setSwitch(Tenant $tenant, Module $module, bool $on): void
    {
        $this->context->run($tenant, function () use ($tenant, $module, $on) {
            DB::transaction(function () use ($module, $on) {
                $row = TenantModule::firstOrNew(['module' => $module->value]);
                $old = $row->exists ? $row->is_enabled : true;
                $row->fill(['is_enabled' => $on, 'changed_at' => now(), 'changed_by' => auth()->id()])->save();

                if ($old !== $on) {
                    $this->audit->log($on ? 'module.enabled' : 'module.disabled', $row,
                        ['is_enabled' => $old], ['is_enabled' => $on], ['module' => $module->value]);
                }
            });
            $this->flush($tenant);
        });
    }

    /** @return array{entitled: list<string>, settings: array<string,bool>, enabled: list<string>} */
    private function state(?Tenant $tenant): array
    {
        $tenant ??= $this->context->getOrFail();

        return Cache::remember($this->cacheKey($tenant->getKey()), self::TTL, fn () => $this->compute($tenant));
    }

    private function compute(Tenant $tenant): array
    {
        $plan = Subscription::where('tenant_id', $tenant->id)->where('is_current', true)->with('plan.moduleRows')->first()?->plan;
        $entitled = $plan ? array_map(fn (Module $m) => $m->value, $plan->modules()) : [];

        $settings = TenantModule::withoutGlobalScopes()->where('tenant_id', $tenant->id)
            ->pluck('is_enabled', 'module')->map(fn ($v) => (bool) $v)->all();

        $resolved = [];
        $isOn = function (Module $m) use (&$isOn, &$resolved, $entitled, $settings): bool {
            if (isset($resolved[$m->value])) {
                return $resolved[$m->value];
            }
            $resolved[$m->value] = false; // cycle guard

            return $resolved[$m->value] = $m->isCore() || (
                in_array($m->value, $entitled, true)
                && ($settings[$m->value] ?? true)
                && array_reduce($m->dependencies(), fn ($ok, Module $d) => $ok && $isOn($d), true)
            );
        };

        $enabled = array_values(array_map(fn (Module $m) => $m->value, array_filter(Module::cases(), $isOn)));

        return ['entitled' => $entitled, 'settings' => $settings, 'enabled' => $enabled];
    }

    private function cacheKey(int $tenantId): string
    {
        return "tenant:{$tenantId}:modules";
    }
}
