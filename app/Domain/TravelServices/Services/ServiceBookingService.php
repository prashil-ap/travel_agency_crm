<?php

namespace App\Domain\TravelServices\Services;

use App\Domain\Audit\AuditLogger;
use App\Domain\Flights\Models\Booking;
use App\Domain\MasterData\Services\ExchangeRateService;
use App\Domain\Modules\Module;
use App\Domain\Parties\Enums\PartyStatus;
use App\Domain\Parties\Models\Customer;
use App\Domain\Parties\Models\Traveller;
use App\Domain\Shared\Money\Money;
use App\Domain\Shared\Numbering\DocumentNumberer;
use App\Domain\Tenancy\TenantContext;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Enums\VisaStatus;
use App\Domain\TravelServices\Exceptions\ServiceRuleViolation;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\Models\ServiceBookingEvent;
use App\Domain\TravelServices\Models\ServiceBookingGuest;
use App\Domain\TravelServices\ServiceType;
use App\Domain\TravelServices\ServiceTypes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Create and manage hotel, visa, tour, holiday, insurance and transfer bookings through one
 * financial core. Amount conventions match flight tickets (see TicketService).
 */
class ServiceBookingService
{
    private const CORE = ['customer_id', 'supplier_id', 'booking_id', 'supplier_reference', 'service_date', 'end_date', 'currency', 'notes'];

    public function __construct(
        private DocumentNumberer $numbers,
        private ExchangeRateService $fx,
        private AuditLogger $audit,
        private TenantContext $context,
    ) {}

    /**
     * @param  array  $core  customer_id, supplier_id?, booking_id?, supplier_reference?, service_date, end_date?, currency?, purchase_cost, selling_price, notes?
     * @param  array  $detail  module-specific fields (see ServiceTypes rules)
     * @param  list<array{full_name?:string, traveller_id?:int, guest_type?:string}>  $guests
     */
    public function create(Module $module, array $core, array $detail, array $guests = []): ServiceBooking
    {
        $type = ServiceTypes::get($module);
        $this->authorize($type->permission('create'));

        $customer = Customer::find($core['customer_id'] ?? null) ?? throw new ServiceRuleViolation('Select a valid customer.');
        if ($customer->status !== PartyStatus::Active) {
            throw new ServiceRuleViolation('This customer is inactive.');
        }
        $this->assertFlightLink($core['booking_id'] ?? null, $customer->id);
        $this->assertDates($type, $core);
        $detail = $this->validatedDetail($type, $detail, $customer->id);

        return DB::transaction(function () use ($type, $module, $core, $detail, $guests, $customer) {
            $service = new ServiceBooking(Arr::only($core, self::CORE));
            $service->currency = strtoupper($core['currency'] ?? $this->fx->baseCurrency());
            $service->forceFill([
                'module' => $module,
                'reference' => $this->numbers->next($type->numberKey),
                'status' => ServiceStatus::Pending,
                'created_by' => auth()->id(),
            ]);
            $this->applyAmounts($service, $core['purchase_cost'] ?? '0', $core['selling_price'] ?? '0', now());
            $service->save();

            $service->{$type->relation}()->create($detail);
            foreach ($guests as $guest) {
                $this->addGuest($service, $guest, $customer->id, audit: false);
            }

            $this->event($service, 'created', details: ['reference' => $service->reference] + $this->amountSnapshot($service));

            return $service->load($type->relation);
        });
    }

    public function update(ServiceBooking $service, array $core, array $detail = []): ServiceBooking
    {
        $type = ServiceTypes::get($service->module);
        $this->authorize($type->permission('update'));

        return DB::transaction(function () use ($service, $type, $core, $detail) {
            $service = $this->lock($service);
            if (! $service->status->isOpen()) {
                throw new ServiceRuleViolation("A {$service->status->label()} service can no longer be edited.");
            }
            $financialChange = array_intersect_key($core, array_flip(['currency', 'purchase_cost', 'selling_price']));
            if ($service->isPosted() && $financialChange) {
                throw new ServiceRuleViolation('This service is posted to accounting; use cancel or refund to correct amounts.');
            }
            if (isset($core['customer_id']) && (int) $core['customer_id'] !== $service->customer_id) {
                throw new ServiceRuleViolation('The customer cannot be changed; cancel and create a new booking.');
            }
            $merged = array_merge($service->only(['service_date', 'end_date']), Arr::only($core, ['service_date', 'end_date']));
            $merged = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v, $merged);
            $this->assertDates($type, $merged);
            $this->assertFlightLink($core['booking_id'] ?? $service->booking_id, $service->customer_id);

            $before = $this->snapshot($service);
            $service->fill(Arr::only($core, array_diff(self::CORE, ['customer_id', 'currency'])));
            if (isset($core['currency'])) {
                $service->currency = strtoupper($core['currency']);
            }
            if ($financialChange) {
                $this->applyAmounts($service, $core['purchase_cost'] ?? $service->purchase_cost, $core['selling_price'] ?? $service->selling_price, $service->created_at);
            }
            $service->save();

            if ($detail) {
                $current = $service->{$type->relation};
                $merged = array_merge($current->only(array_keys($type->rules)), $detail);
                $current->fill($this->validatedDetail($type, $merged, $service->customer_id))->save();
            }

            $after = $this->snapshot($service->refresh());
            $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
            if ($changed || $detail) {
                $this->event($service, 'updated', details: array_filter([
                    'changed' => $changed ?: null,
                    'before' => $changed ? Arr::only($before, $changed) : null,
                    'after' => $changed ? Arr::only($after, $changed) : null,
                    'detail_changed' => $detail ? array_keys($detail) : null,
                ]));
            }

            return $service;
        });
    }

    public function changeStatus(ServiceBooking $service, ServiceStatus $to): ServiceBooking
    {
        $this->authorize(ServiceTypes::get($service->module)->permission('update'));

        return DB::transaction(function () use ($service, $to) {
            $service = $this->lock($service);
            if (! $service->status->canMoveTo($to)) {
                throw new ServiceRuleViolation("Cannot change status from {$service->status->label()} to {$to->label()}.");
            }
            $from = $service->status;
            $service->forceFill(['status' => $to])->save();
            $this->event($service, 'status_changed', details: ['from' => $from->value, 'to' => $to->value]);

            return $service;
        });
    }

    public function cancel(ServiceBooking $service, string $reason, string|int $supplierCharge = '0', string|int $customerCharge = '0'): ServiceBooking
    {
        $this->authorize(ServiceTypes::get($service->module)->permission('cancel'));

        return DB::transaction(function () use ($service, $reason, $supplierCharge, $customerCharge) {
            $service = $this->lock($service);
            if (! $service->status->isOpen()) {
                throw new ServiceRuleViolation("A {$service->status->label()} service cannot be cancelled.");
            }
            $service->forceFill(['status' => ServiceStatus::Cancelled])->save();
            $this->event($service, 'cancelled', compact('supplierCharge', 'customerCharge'), $this->reason($reason));

            return $service;
        });
    }

    public function refund(
        ServiceBooking $service, string $reason,
        string|int $supplierRefund = '0', string|int $customerRefund = '0',
        string|int $supplierCharge = '0', string|int $customerCharge = '0',
    ): ServiceBooking {
        $this->authorize(ServiceTypes::get($service->module)->permission('refund'));

        return DB::transaction(function () use ($service, $reason, $supplierRefund, $customerRefund, $supplierCharge, $customerCharge) {
            $service = $this->lock($service);
            if (in_array($service->status, [ServiceStatus::Refunded], true)) {
                throw new ServiceRuleViolation('This service is already refunded.');
            }
            if (Money::compare($customerRefund, $service->selling_price) > 0) {
                throw new ServiceRuleViolation('Customer refund cannot exceed the selling price.');
            }
            if (Money::compare($supplierRefund, $service->purchase_cost) > 0) {
                throw new ServiceRuleViolation('Supplier refund cannot exceed the purchase cost.');
            }
            $service->forceFill(['status' => ServiceStatus::Refunded])->save();
            $this->event($service, 'refunded', compact('supplierRefund', 'customerRefund', 'supplierCharge', 'customerCharge'), $this->reason($reason));

            return $service;
        });
    }

    /** Visa processing workflow (separate from the financial status). */
    public function updateVisaStatus(ServiceBooking $service, VisaStatus $to, array $data = []): ServiceBooking
    {
        if ($service->module !== Module::Visas) {
            throw new ServiceRuleViolation('Not a visa application.');
        }
        $this->authorize('visas.update');

        return DB::transaction(function () use ($service, $to, $data) {
            $service = $this->lock($service);
            $visa = $service->visaApplication()->lockForUpdate()->firstOrFail();
            if (! $visa->application_status->canMoveTo($to)) {
                throw new ServiceRuleViolation("Cannot move visa from {$visa->application_status->label()} to {$to->label()}.");
            }
            if ($to === VisaStatus::Approved && empty($data['valid_until']) && ! $visa->valid_until) {
                throw new ServiceRuleViolation('Enter the visa validity (valid until) when approving.');
            }
            $changes = Arr::only($data, ['government_reference', 'valid_from', 'valid_until']);
            if (! empty($changes['valid_from']) && ! empty($changes['valid_until']) && Carbon::parse($changes['valid_until'])->lt(Carbon::parse($changes['valid_from']))) {
                throw new ServiceRuleViolation('Valid until cannot be before valid from.');
            }

            $from = $visa->application_status;
            $visa->fill($changes);
            $visa->forceFill(['application_status' => $to])->save();
            $this->event($service, 'status_changed', reason: $data['note'] ?? null, details: ['visa_from' => $from->value, 'visa_to' => $to->value] + $changes);

            return $service;
        });
    }

    public function addGuest(ServiceBooking $service, array $data, ?int $customerId = null, bool $audit = true): ServiceBookingGuest
    {
        if ($audit) {
            $this->authorize(ServiceTypes::get($service->module)->permission('update'));
        }
        $customerId ??= $service->customer_id;

        if (! empty($data['traveller_id'])) {
            $traveller = Traveller::where('customer_id', $customerId)->find($data['traveller_id'])
                ?? throw new ServiceRuleViolation('That traveller does not belong to this customer.');
            $data['full_name'] = ($data['full_name'] ?? null) ?: $traveller->full_name;
        }
        if (empty($data['full_name'])) {
            throw new ServiceRuleViolation('Guest name is required.');
        }

        $guest = $service->guests()->create(Arr::only($data, ['traveller_id', 'full_name', 'guest_type']));
        if ($audit) {
            $this->audit->log('service.guest_added', $service, null, ['guest' => $guest->full_name]);
        }

        return $guest;
    }

    public function delete(ServiceBooking $service): void
    {
        $this->authorize(ServiceTypes::get($service->module)->permission('delete'));
        if ($service->status !== ServiceStatus::Pending || $service->isPosted()) {
            throw new ServiceRuleViolation('Only pending services can be deleted; cancel confirmed services instead.');
        }
        $this->audit->log('service.deleted', $service, ['reference' => $service->reference]);
        $service->delete();
    }

    /** @return array{revenue:string, cost:string, profit:string, currency:string} */
    public function profitability(ServiceBooking $service): array
    {
        $events = $service->events()->get();
        $sum = fn (string $col) => Money::add('0', ...$events->pluck($col)->all());

        $revenue = Money::sub(Money::add($service->selling_price_base, $sum('customer_charge_base')), $sum('customer_refund_base'));
        $cost = Money::sub(Money::add($service->purchase_cost_base, $sum('supplier_charge_base')), $sum('supplier_refund_base'));

        return [
            'revenue' => Money::round($revenue, 3),
            'cost' => Money::round($cost, 3),
            'profit' => Money::round(Money::sub($revenue, $cost), 3),
            'currency' => $this->context->getOrFail()->base_currency,
        ];
    }

    // ------------------------------------------------------------------ internals

    private function validatedDetail(ServiceType $type, array $detail, int $customerId): array
    {
        $validator = Validator::make($detail, $type->rules);
        if ($validator->fails()) {
            throw new ServiceRuleViolation($validator->errors()->first());
        }
        $clean = Arr::only($validator->validated(), array_keys($type->rules));
        $clean = array_filter($clean, fn ($k) => ! str_contains($k, '.'), ARRAY_FILTER_USE_KEY);

        if (! empty($clean['traveller_id']) && ! Traveller::where('customer_id', $customerId)->whereKey($clean['traveller_id'])->exists()) {
            throw new ServiceRuleViolation('That traveller does not belong to this customer.');
        }
        foreach (['country', 'applicant_nationality', 'destination_country'] as $c) {
            if (! empty($clean[$c])) {
                $clean[$c] = strtoupper($clean[$c]);
            }
        }
        if (! empty($clean['passport_number'])) {
            $clean['passport_number'] = strtoupper($clean['passport_number']);
        }

        return $clean;
    }

    private function assertDates(ServiceType $type, array $core): void
    {
        if (empty($core['service_date'])) {
            throw new ServiceRuleViolation('The service date is required.');
        }
        $start = Carbon::parse($core['service_date']);
        $end = ! empty($core['end_date']) ? Carbon::parse($core['end_date']) : null;

        if ($type->endDateRequired && ! $end) {
            throw new ServiceRuleViolation('The end date is required.');
        }
        if ($end && ($type->endAfterStart ? $end->lte($start) : $end->lt($start))) {
            throw new ServiceRuleViolation($type->endDateLabel);
        }
    }

    private function assertFlightLink(?int $bookingId, int $customerId): void
    {
        if ($bookingId && ! Booking::where('customer_id', $customerId)->whereKey($bookingId)->exists()) {
            throw new ServiceRuleViolation('The linked flight booking must belong to the same customer.');
        }
    }

    private function applyAmounts(ServiceBooking $service, string|int|float $cost, string|int|float $sell, \DateTimeInterface|string $date): void
    {
        $cost = Money::round($cost, 3);
        $sell = Money::round($sell, 3);
        if (Money::compare($cost, '0') < 0 || Money::compare($sell, '0') < 0) {
            throw new ServiceRuleViolation('Amounts cannot be negative.');
        }
        $c = $this->fx->toBase($cost, $service->currency, $date);
        $s = $this->fx->toBase($sell, $service->currency, $date);

        $service->forceFill([
            'purchase_cost' => $cost, 'selling_price' => $sell, 'exchange_rate' => $c['rate'],
            'purchase_cost_base' => $c['base_amount'], 'selling_price_base' => $s['base_amount'],
            'profit_base' => Money::round(Money::sub($s['base_amount'], $c['base_amount']), 3),
        ]);
    }

    private function event(ServiceBooking $service, string $type, array $amounts = [], ?string $reason = null, array $details = []): ServiceBookingEvent
    {
        $map = ['supplierCharge' => 'supplier_charge', 'customerCharge' => 'customer_charge', 'supplierRefund' => 'supplier_refund', 'customerRefund' => 'customer_refund'];
        $row = ['service_booking_id' => $service->id, 'type' => $type, 'reason' => $reason, 'details' => $details ?: null, 'user_id' => auth()->id()];

        $hasAmounts = false;
        foreach ($map as $in => $col) {
            $v = Money::round($amounts[$in] ?? '0', 3);
            if (Money::compare($v, '0') < 0) {
                throw new ServiceRuleViolation('Charges and refunds cannot be negative.');
            }
            $row[$col] = $v;
            $hasAmounts = $hasAmounts || Money::compare($v, '0') > 0;
        }
        if ($hasAmounts) {
            $today = now()->toDateString();
            $row['currency'] = $service->currency;
            $row['exchange_rate'] = $this->fx->rateFor($service->currency, $today);
            foreach ($map as $col) {
                $row["{$col}_base"] = $this->fx->toBase($row[$col], $service->currency, $today)['base_amount'];
            }
        }

        return ServiceBookingEvent::create($row);
    }

    private function snapshot(ServiceBooking $s): array
    {
        return [
            'supplier_id' => (string) $s->supplier_id, 'booking_id' => (string) $s->booking_id,
            'supplier_reference' => (string) $s->supplier_reference,
            'service_date' => $s->service_date?->format('Y-m-d'), 'end_date' => (string) $s->end_date?->format('Y-m-d'),
            'currency' => $s->currency, 'purchase_cost' => $s->purchase_cost, 'selling_price' => $s->selling_price,
        ];
    }

    private function amountSnapshot(ServiceBooking $s): array
    {
        return ['currency' => $s->currency, 'exchange_rate' => $s->exchange_rate, 'purchase_cost' => $s->purchase_cost, 'selling_price' => $s->selling_price];
    }

    private function lock(ServiceBooking $service): ServiceBooking
    {
        return ServiceBooking::lockForUpdate()->findOrFail($service->id);
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ServiceRuleViolation('A reason is required.');
        }

        return mb_substr($reason, 0, 255);
    }

    private function authorize(string $permission): void
    {
        if (! auth()->user()?->can($permission)) {
            throw new AuthorizationException('You are not allowed to do this.');
        }
    }
}
