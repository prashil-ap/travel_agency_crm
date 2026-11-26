<?php

namespace App\Domain\Parties\Enums;

enum SupplierType: string
{
    use \App\Support\TranslatedLabel;

    case Airline = 'airline';
    case Consolidator = 'consolidator';
    case Hotel = 'hotel';
    case Visa = 'visa';
    case TourOperator = 'tour_operator';
    case Insurance = 'insurance';
    case Transport = 'transport';
    case Other = 'other';

    public function englishLabel(): string
    {
        return match ($this) {
            self::Airline => 'Airline',
            self::Consolidator => 'Ticket consolidator / GSA',
            self::Hotel => 'Hotel / bed bank',
            self::Visa => 'Visa agency / embassy',
            self::TourOperator => 'Tour operator / DMC',
            self::Insurance => 'Insurance provider',
            self::Transport => 'Transport provider',
            self::Other => 'Other',
        };
    }
}
