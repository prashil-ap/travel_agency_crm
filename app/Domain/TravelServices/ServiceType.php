<?php

namespace App\Domain\TravelServices;

use App\Domain\Modules\Module;

/** Definition of one travel service module (see ServiceTypes). */
final class ServiceType
{
    /**
     * @param  class-string<\App\Domain\TravelServices\Models\ServiceDetail>  $detailClass
     * @param  array<string, string>  $rules  validation rules for the detail fields
     */
    public function __construct(
        public readonly Module $module,
        public readonly string $label,
        public readonly string $numberKey,
        public readonly string $numberPrefix,
        public readonly string $permissionPrefix,
        public readonly string $relation,
        public readonly string $detailClass,
        public readonly array $rules,
        public readonly bool $endDateRequired = false,
        public readonly string $endDateLabel = 'End date cannot be before the start date.',
        public readonly bool $endAfterStart = false, // strictly after (hotel nights) vs. on/after
    ) {}

    public function permission(string $action): string
    {
        return "{$this->permissionPrefix}.{$action}";
    }
}
