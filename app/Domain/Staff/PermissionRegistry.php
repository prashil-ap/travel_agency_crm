<?php

namespace App\Domain\Staff;

use App\Domain\Modules\Module;

/**
 * The complete permission catalogue. Names are permanent identifiers: add new ones freely,
 * never rename existing ones. Each permission belongs to a module (or null = organisation
 * settings, always available) and is only effective while that module is enabled.
 */
final class PermissionRegistry
{
    /** @return array<string, array{module: ?Module, label: string}> */
    public static function all(): array
    {
        static $all = null;

        return $all ??= self::build();
    }

    public static function exists(string $name): bool
    {
        return isset(self::all()[$name]);
    }

    public static function moduleOf(string $name): ?Module
    {
        return self::all()[$name]['module'] ?? null;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::all());
    }

    /** Grouped for permission editors: [group label => [name => label]]. @return array<string, array<string,string>> */
    public static function grouped(?callable $moduleFilter = null): array
    {
        $groups = [];
        foreach (self::all() as $name => $def) {
            if ($moduleFilter && $def['module'] && ! $moduleFilter($def['module'])) {
                continue;
            }
            $groups[$def['module']?->label() ?? 'Organisation settings'][$name] = $def['label'];
        }

        return $groups;
    }

    private static function build(): array
    {
        $p = [];
        $add = function (?Module $module, string $prefix, array $actions) use (&$p) {
            foreach ($actions as $action => $label) {
                $p["{$prefix}.{$action}"] = ['module' => $module, 'label' => $label];
            }
        };
        $crud = fn (string $noun) => [
            'view' => "View {$noun}", 'create' => "Create {$noun}", 'update' => "Edit {$noun}",
            'delete' => "Delete {$noun}", 'export' => "Export {$noun}",
        ];

        // Organisation settings (no module: always available)
        $add(null, 'settings', [
            'manage' => 'Manage organisation settings', 'modules' => 'Enable / disable modules',
            'master_data' => 'Manage master data (custom airlines/airports, service categories)',
            'exchange_rates' => 'Manage exchange rates',
        ]);

        // Core modules
        $add(Module::Dashboard, 'dashboard', ['view' => 'View dashboard', 'financial' => 'View financial dashboard figures']);
        $add(Module::Customers, 'customers', $crud('customers'));
        $add(Module::Flights, 'bookings', $crud('bookings') + [
            'cancel' => 'Cancel bookings and tickets', 'reissue' => 'Reissue / change tickets', 'refund' => 'Process ticket refunds',
        ]);
        $add(Module::Invoicing, 'invoices', $crud('invoices') + [
            'void' => 'Void invoices', 'discount' => 'Apply discounts', 'credit_notes' => 'Issue credit / debit notes',
        ]);
        $add(Module::Invoicing, 'receipts', ['create' => 'Record customer receipts', 'view' => 'View receipts']);
        $add(Module::Staff, 'staff', ['view' => 'View staff', 'manage' => 'Add, edit and deactivate staff']);
        $add(Module::Staff, 'roles', ['manage' => 'Manage roles and permissions']);

        // Optional travel modules
        foreach ([
            [Module::Hotels, 'hotels', 'hotel bookings'], [Module::Visas, 'visas', 'visa applications'],
            [Module::Tours, 'tours', 'tour bookings'], [Module::Holidays, 'holidays', 'holiday packages'],
            [Module::Insurance, 'insurance', 'insurance policies'], [Module::Transport, 'transport', 'transfers'],
        ] as [$module, $prefix, $noun]) {
            $add($module, $prefix, $crud($noun) + [
                'cancel' => "Cancel {$noun} (with charges)",
                'refund' => "Record {$noun} refunds",
            ]);
        }

        $add(Module::Suppliers, 'suppliers', $crud('suppliers') + ['payments' => 'Record supplier payments', 'bills' => 'Record supplier bills (credit purchases)']);
        $add(Module::Credit, 'credit', [
            'view' => 'View customer credit', 'manage_limits' => 'Set credit limits and terms',
            'override_limit' => 'Override credit limits (with reason)', 'hold' => 'Place / release account holds',
        ]);
        $add(Module::Expenses, 'expenses', $crud('expenses') + ['recurring' => 'Manage recurring expenses', 'approve' => 'Approve / reject expenses and record expense payments']);
        $add(Module::Accounting, 'accounting', [
            'view' => 'View books and ledgers', 'journal' => 'Create journal vouchers',
            'cash' => 'Record cash / bank payments and receipts', 'verify' => 'Verify (approve / reject) financial entries',
            'reverse' => 'Post reversal entries', 'periods' => 'Manage accounting periods and year-end',
            'chart' => 'Manage chart of accounts', 'reports' => 'View financial statements', 'export' => 'Export accounting data',
        ]);
        $add(Module::AdvancedReports, 'reports', ['advanced' => 'View advanced reports', 'export' => 'Export advanced reports']);

        return $p;
    }
}
