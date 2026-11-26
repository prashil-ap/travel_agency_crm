<?php

namespace App\Domain\Flights\Models;

use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only ticket history. Charges/refunds are recorded in both transaction and base
 * currency and are what accounting (Phase 14) will post: whether an amount is income or
 * expense depends on the direction (supplier vs customer), never assumed by event type.
 */
class TicketEvent extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'booking_id', 'ticket_id', 'type', 'currency', 'exchange_rate',
        'supplier_charge', 'customer_charge', 'supplier_refund', 'customer_refund',
        'supplier_charge_base', 'customer_charge_base', 'supplier_refund_base', 'customer_refund_base',
        'reason', 'details', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'type' => TicketEventType::class,
            'details' => 'array',
            'exchange_rate' => 'decimal:8',
            'supplier_charge' => 'decimal:3', 'customer_charge' => 'decimal:3',
            'supplier_refund' => 'decimal:3', 'customer_refund' => 'decimal:3',
            'supplier_charge_base' => 'decimal:3', 'customer_charge_base' => 'decimal:3',
            'supplier_refund_base' => 'decimal:3', 'customer_refund_base' => 'decimal:3',
            'created_at' => 'datetime',
            'financially_posted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (TicketEvent $e) {
            // Only accounting may stamp the posting time; nothing else ever changes.
            if (array_diff(array_keys($e->getDirty()), ['financially_posted_at', 'journal_entry_id'])) {
                throw new LogicException('Ticket history is append-only.');
            }
        });
        static::deleting(fn () => throw new LogicException('Ticket history is append-only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
    public function journalEntry(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Domain\Accounting\Models\JournalEntry::class);
    }
}
