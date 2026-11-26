<?php

namespace App\Domain\Expenses\Enums;

enum ExpenseStatus: string
{
    use \App\Support\TranslatedLabel;

    case Draft = 'draft';
    case PendingVerification = 'pending_verification';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Void = 'void';

    public function englishLabel(): string
    {
        return match ($this) {
            self::PendingVerification => 'Pending verification',
            default => ucfirst($this->value),
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::PendingVerification => 'warning',
            self::Approved => 'success',
            self::Rejected, self::Void => 'danger',
        };
    }

    /** The creator may still edit it. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Rejected], true);
    }
}
