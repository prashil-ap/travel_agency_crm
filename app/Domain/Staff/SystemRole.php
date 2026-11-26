<?php

namespace App\Domain\Staff;

/**
 * Default roles provisioned for every tenant. Their permissions are a starting point and remain
 * editable by the organisation (subject to the admin-lockout guard).
 */
enum SystemRole: string
{
    use \App\Support\TranslatedLabel;

    case OrganisationAdmin = 'organisation_admin';
    case Manager = 'manager';
    case BookingStaff = 'booking_staff';
    case Accountant = 'accountant';
    case Cashier = 'cashier';
    case Auditor = 'auditor';

    public function englishLabel(): string
    {
        return match ($this) {
            self::OrganisationAdmin => 'Organisation Admin',
            self::Manager => 'Manager',
            self::BookingStaff => 'Booking Staff',
            self::Accountant => 'Accountant',
            self::Cashier => 'Cashier',
            self::Auditor => 'Auditor',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::OrganisationAdmin => 'Full access, including staff, roles and settings.',
            self::Manager => 'Runs operations and sees finances; cannot verify entries or change settings.',
            self::BookingStaff => 'Customers and bookings. No accounting access.',
            self::Accountant => 'Accounting, verification, expenses, credit and financial reports.',
            self::Cashier => 'Records customer receipts and cash payments.',
            self::Auditor => 'Read-only access to records and reports, with export.',
        };
    }

    /** @return list<string> */
    public function defaultPermissions(): array
    {
        $all = PermissionRegistry::names();
        $match = fn (array $patterns) => array_values(array_filter($all, function ($p) use ($patterns) {
            foreach ($patterns as $pattern) {
                if (fnmatch($pattern, $p)) {
                    return true;
                }
            }

            return false;
        }));
        $travel = ['hotels', 'visas', 'tours', 'holidays', 'insurance', 'transport'];

        return match ($this) {
            self::OrganisationAdmin => $all,

            self::Manager => array_values(array_diff($all, [
                'settings.manage', 'settings.modules', 'roles.manage',
                'accounting.verify', 'accounting.periods', 'accounting.chart',
            ])),

            self::BookingStaff => $match([
                'dashboard.view', 'customers.view', 'customers.create', 'customers.update',
                'bookings.view', 'bookings.create', 'bookings.update', 'bookings.cancel', 'bookings.reissue',
                'invoices.view', 'invoices.create', 'suppliers.view',
                ...array_merge(...array_map(fn ($t) => ["{$t}.view", "{$t}.create", "{$t}.update", "{$t}.cancel"], $travel)),
            ]),

            self::Accountant => $match([
                'dashboard.*', 'customers.view', 'customers.export', 'bookings.view', 'bookings.export', 'bookings.refund',
                'invoices.*', 'receipts.*', 'suppliers.*', 'credit.*', 'expenses.*', 'accounting.*', 'reports.*',
                'settings.exchange_rates',
                ...array_map(fn ($t) => "{$t}.view", $travel),
                ...array_map(fn ($t) => "{$t}.refund", $travel),
            ]),

            self::Cashier => $match([
                'dashboard.view', 'customers.view', 'invoices.view', 'receipts.*', 'accounting.cash',
                'expenses.view', 'expenses.create', 'suppliers.view',
            ]),

            self::Auditor => $match([
                '*.view', '*.export', 'dashboard.financial', 'accounting.reports', 'reports.advanced',
            ]),
        };
    }
}
