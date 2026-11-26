<?php

namespace App\Domain\Parties\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Parties\Enums\CreditStatus;
use App\Domain\Parties\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only way to change a customer's credit configuration. Requires the Credit module and the
 * matching permission; every change is audited with before/after values.
 * (Credit utilisation and limit enforcement on transactions arrive in Phase 13.)
 */
class CreditProfileService
{
    public function __construct(private AuditLogger $audit) {}

    /** @param array{credit_enabled:bool, credit_limit:string|int|float, payment_terms_days:int} $data */
    public function updateTerms(Customer $customer, array $data): void
    {
        $this->authorize('credit.manage_limits');

        $limit = (string) $data['credit_limit'];
        if (! is_numeric($limit) || bccomp($limit, '0', 3) < 0) {
            throw new InvalidArgumentException('Credit limit must be zero or more.');
        }
        $terms = (int) $data['payment_terms_days'];
        if ($terms < 0 || $terms > 365) {
            throw new InvalidArgumentException('Payment terms must be between 0 and 365 days.');
        }

        $this->apply($customer, 'customer.credit_terms_changed', [
            'credit_enabled' => (bool) $data['credit_enabled'],
            'credit_limit' => bcadd($limit, '0', 3),
            'payment_terms_days' => $terms,
        ]);
    }

    public function hold(Customer $customer, CreditStatus $status, string $reason): void
    {
        $this->authorize('credit.hold');
        if ($status === CreditStatus::Active) {
            throw new InvalidArgumentException('Use release() to reactivate credit.');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required.');
        }

        $this->apply($customer, 'customer.credit_hold', ['credit_status' => $status, 'credit_hold_reason' => $reason]);
        app(\App\Domain\Notifications\FinancialAlerts::class)->accountHold($customer, $status->label(), $reason);
    }

    public function release(Customer $customer): void
    {
        $this->authorize('credit.hold');
        $this->apply($customer, 'customer.credit_released', ['credit_status' => CreditStatus::Active, 'credit_hold_reason' => null]);
    }

    private function apply(Customer $customer, string $action, array $changes): void
    {
        DB::transaction(function () use ($customer, $action, $changes) {
            $locked = Customer::lockForUpdate()->findOrFail($customer->id);
            $old = collect(array_keys($changes))->mapWithKeys(fn ($k) => [$k => $this->plain($locked->getAttribute($k))])->all();

            $locked->forceFill($changes)->save();
            $new = collect(array_keys($changes))->mapWithKeys(fn ($k) => [$k => $this->plain($locked->getAttribute($k))])->all();

            if ($old !== $new) {
                $this->audit->log($action, $locked, $old, $new);
            }
            $customer->setRawAttributes($locked->getAttributes(), true);
        });
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to change customer credit settings.');
        }
    }

    private function plain(mixed $v): mixed
    {
        return $v instanceof \BackedEnum ? $v->value : $v;
    }
}
