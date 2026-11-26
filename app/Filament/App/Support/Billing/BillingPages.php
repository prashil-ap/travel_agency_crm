<?php

namespace App\Filament\App\Support\Billing;

use App\Domain\Billing\Exceptions\BillingRuleViolation;
use App\Domain\Billing\Services\BillableItems;
use App\Domain\MasterData\Exceptions\MissingExchangeRate;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;

final class BillingPages
{
    public const HEADER_KEYS = ['customer_id', 'currency', 'issue_date', 'due_date', 'valid_until', 'related_document_id', 'customer_reference', 'notes', 'terms'];

    /**
     * Split form state into header data and lines; append selected booking items as lines.
     *
     * @return array{0: array, 1: list<array>}
     */
    public static function split(array $data): array
    {
        $lines = array_values(array_filter($data['lines'] ?? [], fn ($l) => trim((string) ($l['description'] ?? '')) !== '' || ! empty($l['source'])));

        if (! empty($data['booking_items']) && ! empty($data['customer_id'])) {
            $items = app(BillableItems::class)->forCustomer((int) $data['customer_id'], $data['currency']);
            foreach ($data['booking_items'] as $key) {
                if (isset($items[$key])) {
                    $lines[] = ['source' => $key, 'description' => $items[$key]['description'], 'quantity' => '1', 'unit_price' => $items[$key]['amount'], 'discount_amount' => '0', 'tax_rate_id' => null];
                }
            }
        }

        return [Arr::only($data, self::HEADER_KEYS), $lines];
    }

    public static function attempt(callable $callback, string $failTitle = 'Not saved'): mixed
    {
        try {
            return $callback();
        } catch (BillingRuleViolation|MissingExchangeRate|AuthorizationException|\App\Domain\Parties\Exceptions\CreditLimitExceeded|\App\Domain\Accounting\Exceptions\PostingRejected $e) {
            Notification::make()->danger()->title($failTitle)->body(__($e->getMessage()))->send();

            throw new Halt;
        }
    }

    /** Lines of a document as repeater state. */
    public static function lineState($doc): array
    {
        return $doc->lines->map(fn ($l) => [
            'source' => $l->source_type ? array_search($l->source_type, \App\Domain\Billing\Services\BillingService::SOURCES, true).':'.$l->source_id : null,
            'description' => $l->description, 'service_category_id' => $l->service_category_id, 'quantity' => $l->quantity,
            'unit_price' => $l->unit_price, 'discount_amount' => $l->discount_amount, 'tax_rate_id' => $l->tax_rate_id,
        ])->all();
    }
}
