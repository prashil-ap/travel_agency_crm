<?php

namespace App\Filament\App\Support\Services;

use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use App\Domain\TravelServices\Exceptions\ServiceRuleViolation;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;

/** Helpers shared by the module create/edit/view pages. */
final class ServicePages
{
    public const CORE_KEYS = ['customer_id', 'supplier_id', 'booking_id', 'supplier_reference', 'service_date', 'end_date', 'currency', 'purchase_cost', 'selling_price', 'notes'];

    /** @return array{0: array, 1: array} [core, detail] */
    public static function split(array $data): array
    {
        return [Arr::only($data, self::CORE_KEYS), $data['detail'] ?? []];
    }

    /** Run a service call; show a friendly message and stop on business-rule errors. */
    public static function attempt(callable $callback, string $failTitle = 'Not saved'): mixed
    {
        try {
            return $callback();
        } catch (ServiceRuleViolation|MissingExchangeRate|AuthorizationException $e) {
            Notification::make()->danger()->title($failTitle)->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }
}
