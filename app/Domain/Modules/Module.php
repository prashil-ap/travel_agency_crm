<?php

namespace App\Domain\Modules;

/**
 * Every business module in the product. The enum value is the permanent key stored in the database:
 * never rename a case value once deployed.
 */
enum Module: string
{
    use \App\Support\TranslatedLabel;

    // Core: always available to every tenant, cannot be disabled.
    case Dashboard = 'dashboard';
    case Customers = 'customers';
    case Flights = 'flights';
    case Invoicing = 'invoicing';
    case Staff = 'staff';

    // Optional: must be in the plan (level 1) and enabled by the organisation (level 2).
    case Hotels = 'hotels';
    case Visas = 'visas';
    case Tours = 'tours';
    case Holidays = 'holidays';
    case Insurance = 'insurance';
    case Transport = 'transport';
    case Suppliers = 'suppliers';
    case Credit = 'credit';
    case Expenses = 'expenses';
    case Accounting = 'accounting';
    case AdvancedReports = 'advanced_reports';

    public function isCore(): bool
    {
        return in_array($this, [self::Dashboard, self::Customers, self::Flights, self::Invoicing, self::Staff], true);
    }

    /**
     * Modules that must also be enabled for this one to work.
     *
     * @return list<self>
     */
    public function dependencies(): array
    {
        return match ($this) {
            self::Holidays => [self::Tours],
            self::Credit => [self::Accounting],
            self::AdvancedReports => [self::Accounting],
            default => [],
        };
    }

    public function englishLabel(): string
    {
        return match ($this) {
            self::Dashboard => 'Dashboard',
            self::Customers => 'Customer Management',
            self::Flights => 'Flight Ticket Management',
            self::Invoicing => 'Invoicing & Billing',
            self::Staff => 'Staff Management',
            self::Hotels => 'Hotel Booking',
            self::Visas => 'Visa Processing',
            self::Tours => 'Tour Packages',
            self::Holidays => 'Holiday Packages',
            self::Insurance => 'Travel Insurance',
            self::Transport => 'Transport & Transfers',
            self::Suppliers => 'Supplier Management',
            self::Credit => 'Credit Management',
            self::Expenses => 'Expense Management',
            self::Accounting => 'Finance & Accounting',
            self::AdvancedReports => 'Advanced Reporting',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Dashboard => 'Operational overview for the agency.',
            self::Customers => 'Individual and corporate customers.',
            self::Flights => 'Manual booking, passenger and ticket management.',
            self::Invoicing => 'Quotations, invoices, receipts and credit/debit notes.',
            self::Staff => 'Staff accounts, roles and permissions.',
            self::Hotels => 'Hotel reservations billed through central invoicing.',
            self::Visas => 'Visa applications, documents and charges.',
            self::Tours => 'Tour package bookings.',
            self::Holidays => 'Holiday packages (built on tour packages).',
            self::Insurance => 'Travel insurance policies.',
            self::Transport => 'Transfers and ground transport.',
            self::Suppliers => 'Supplier accounts, purchases and payables.',
            self::Credit => 'Customer credit limits, ageing and reminders (needs accounting).',
            self::Expenses => 'Daily and recurring business expenses.',
            self::Accounting => 'Day Book, Cash/Bank Book, journals, ledgers and statements.',
            self::AdvancedReports => 'Advanced financial and operational reports (needs accounting).',
        };
    }

    /** @return list<self> */
    public static function core(): array
    {
        return array_values(array_filter(self::cases(), fn (self $m) => $m->isCore()));
    }

    /** @return list<self> */
    public static function optional(): array
    {
        return array_values(array_filter(self::cases(), fn (self $m) => ! $m->isCore()));
    }

    /** Optional modules that directly depend on this one. @return list<self> */
    public function dependents(): array
    {
        return array_values(array_filter(self::cases(), fn (self $m) => in_array($this, $m->dependencies(), true)));
    }

    /** @return array<string, string> */
    public static function optionalOptions(): array
    {
        return collect(self::optional())->mapWithKeys(fn (self $m) => [$m->value => $m->label()])->all();
    }
}
