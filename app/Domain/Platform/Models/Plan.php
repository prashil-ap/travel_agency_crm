<?php

namespace App\Domain\Platform\Models;

use App\Domain\Modules\Module;
use App\Domain\Platform\Enums\BillingInterval;
use Illuminate\Support\Facades\DB;
use Database\Factories\PlanFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[UseFactory(PlanFactory::class)]
class Plan extends Model
{
    use HasFactory;

    protected $attributes = [
        'currency' => 'OMR', 'trial_days' => 14, 'grace_days' => 7, 'monthly_price' => '0.000',
        'annual_price' => '0.000', 'is_active' => true, 'is_public' => true, 'sort_order' => 0,
        'allows_custom_roles' => false,
    ];

    protected $fillable = [
        'code', 'name', 'description', 'monthly_price', 'annual_price', 'currency', 'trial_days', 'grace_days',
        'max_users', 'max_branches', 'max_storage_mb', 'allows_custom_roles',
        'extra_limits', 'is_active', 'is_public', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            // decimal:3 keeps money as strings, never floats.
            'monthly_price' => 'decimal:3',
            'annual_price' => 'decimal:3',
            'max_users' => 'integer',
            'max_branches' => 'integer',
            'max_storage_mb' => 'integer',
            'trial_days' => 'integer',
            'grace_days' => 'integer',
            'allows_custom_roles' => 'boolean',
            'extra_limits' => 'array',
            'is_active' => 'boolean',
            'is_public' => 'boolean',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function moduleRows(): HasMany
    {
        return $this->hasMany(PlanModule::class);
    }

    /** Optional modules included in this plan (core modules are always included). @return list<Module> */
    public function modules(): array
    {
        return $this->moduleRows->map(fn (PlanModule $r) => Module::tryFrom($r->module))->filter()->values()->all();
    }

    public function includesModule(Module $module): bool
    {
        return $module->isCore() || in_array($module, $this->modules(), true);
    }

    /**
     * Replace the plan's optional modules. Dependencies are added automatically so a plan can never
     * contain a module without what it needs.
     *
     * @param  list<Module|string>  $modules
     */
    public function syncModules(array $modules): void
    {
        $set = [];
        $add = function (Module $m) use (&$set, &$add) {
            if ($m->isCore() || isset($set[$m->value])) {
                return;
            }
            $set[$m->value] = true;
            foreach ($m->dependencies() as $dep) {
                $add($dep);
            }
        };
        foreach ($modules as $m) {
            $add($m instanceof Module ? $m : Module::from($m));
        }

        DB::transaction(function () use ($set) {
            $this->moduleRows()->whereNotIn('module', array_keys($set))->delete();
            foreach (array_keys($set) as $key) {
                $this->moduleRows()->firstOrCreate(['module' => $key]);
            }
        });

        $this->unsetRelation('moduleRows');
        app(\App\Domain\Modules\ModuleAccess::class)->flushPlan($this);
    }

    public function priceFor(BillingInterval $interval): string
    {
        return $interval === BillingInterval::Annual ? $this->annual_price : $this->monthly_price;
    }
}
