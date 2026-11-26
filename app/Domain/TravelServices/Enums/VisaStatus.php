<?php

namespace App\Domain\TravelServices\Enums;

enum VisaStatus: string
{
    use \App\Support\TranslatedLabel;

    case Draft = 'draft';
    case Submitted = 'submitted';
    case InProcess = 'in_process';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Collected = 'collected';

    public function englishLabel(): string
    {
        return match ($this) {
            self::InProcess => 'In process',
            default => ucfirst($this->value),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Submitted, self::InProcess => 'info',
            self::Approved, self::Collected => 'success',
            self::Rejected => 'danger',
        };
    }

    public function canMoveTo(self $to): bool
    {
        return match ($this) {
            self::Draft => $to === self::Submitted,
            self::Submitted => in_array($to, [self::InProcess, self::Approved, self::Rejected], true),
            self::InProcess => in_array($to, [self::Approved, self::Rejected], true),
            self::Approved => $to === self::Collected,
            default => false,
        };
    }
}
