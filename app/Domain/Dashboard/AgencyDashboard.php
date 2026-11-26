<?php

namespace App\Domain\Dashboard;

use App\Domain\Accounting\Enums\AccountType;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalLine;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Billing\Enums\DocumentStatus;
use App\Domain\Billing\Enums\DocumentType;
use App\Domain\Billing\Models\Receipt;
use App\Domain\Billing\Models\SalesDocument;
use App\Domain\Flights\Enums\TicketEventType;
use App\Domain\Flights\Enums\TicketStatus;
use App\Domain\Flights\Models\Booking;
use App\Domain\Flights\Models\Ticket;
use App\Domain\Flights\Models\TicketEvent;
use App\Domain\Flights\Models\TicketSegment;
use App\Domain\Modules\Module;
use App\Domain\Modules\ModuleAccess;
use App\Domain\Shared\Money\Money;
use App\Domain\Tenancy\TenantContext;
use App\Domain\TravelServices\Enums\ServiceStatus;
use App\Domain\TravelServices\Models\ServiceBooking;
use App\Domain\TravelServices\ServiceTypes;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Figures for the agency dashboard. Everything comes from source records (bookings, tickets,
 * issued documents) or from the ledger (cash, bank, income, expenses): nothing is estimated or
 * invented, and each section is returned only if the user may see it.
 * All amounts are in the tenant's base currency.
 */
class AgencyDashboard
{
    public function __construct(private TenantContext $context, private ModuleAccess $modules) {}

    public function for(User $user): array
    {
        $today = now()->toDateString();
        $monthStart = now()->startOfMonth()->toDateString();

        return [
            'currency' => $this->context->getOrFail()->base_currency,
            'today' => $today,
            'focus' => $this->focus($user),
            'operations' => $user->can('bookings.view') ? $this->operations($today, $monthStart) : null,
            'services' => $this->services($user),
            'sales' => $user->can('invoices.view') ? $this->sales($today, $monthStart) : null,
            'finance' => $user->can('accounting.view') && $this->modules->enabled(Module::Accounting) ? $this->finance($today, $monthStart) : null,
            'activity' => $user->can('settings.manage') || $user->can('accounting.view') ? $this->activity() : null,
            'actions' => $this->quickActions($user),
        ];
    }

    /** "finance" for accountants/cashiers, "operations" for everyone else. */
    private function focus(User $user): string
    {
        $financeRole = ($user->can('accounting.verify') || $user->can('accounting.cash')) && ! $user->can('bookings.create');

        return $financeRole || ($user->can('accounting.verify') && ! $user->can('settings.manage')) ? 'finance' : 'operations';
    }

    private function operations(string $today, string $monthStart): array
    {
        $live = fn () => Ticket::whereNotIn('status', [TicketStatus::Void, TicketStatus::Reissued]);

        return [
            'bookings_total' => Booking::count(),
            'bookings_today' => Booking::whereDate('booking_date', $today)->count(),
            'tickets_month' => $live()->whereDate('issue_date', '>=', $monthStart)->count(),
            'ticket_sales_month' => Money::round(Money::add('0', ...$live()->whereDate('issue_date', '>=', $monthStart)->pluck('selling_price_base')->all()), 3),
            'recent_bookings' => Booking::with('customer')->withCount('tickets')->latest('id')->limit(6)->get(),
            'departures' => TicketSegment::with(['ticket.passenger', 'ticket.booking', 'departureAirport', 'arrivalAirport', 'airline'])
                ->whereHas('ticket', fn ($q) => $q->where('status', TicketStatus::Issued))
                ->whereBetween('departure_at', [now()->startOfDay(), now()->addDays(7)->endOfDay()])
                ->orderBy('departure_at')->limit(8)->get(),
            'cancellations' => TicketEvent::with(['ticket.booking'])->where('type', TicketEventType::Cancelled)
                ->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(5)->get(),
        ];
    }

    private function services(User $user): ?array
    {
        $visible = collect(ServiceTypes::all())
            ->filter(fn ($t) => $this->modules->enabled($t->module) && $user->can($t->permission('view')))
            ->map(fn ($t) => $t->module->value)->values()->all();

        if (! $visible) {
            return null;
        }

        return [
            'pending' => ServiceBooking::whereIn('module', $visible)->where('status', ServiceStatus::Pending)->count(),
            'upcoming' => ServiceBooking::with('customer')->whereIn('module', $visible)
                ->whereIn('status', [ServiceStatus::Pending, ServiceStatus::Confirmed])
                ->whereBetween('service_date', [now()->toDateString(), now()->addDays(14)->toDateString()])
                ->orderBy('service_date')->limit(6)->get(),
        ];
    }

    private function sales(string $today, string $monthStart): array
    {
        $issued = fn () => SalesDocument::whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid, DocumentStatus::Paid]);
        $open = SalesDocument::with('customer')->whereIn('type', [DocumentType::Invoice, DocumentType::DebitNote])
            ->whereIn('status', [DocumentStatus::Issued, DocumentStatus::PartiallyPaid])->get();

        $outstanding = $overdue = '0';
        $overdueCount = 0;
        foreach ($open as $doc) {
            $base = Money::mul($doc->outstanding(), $doc->exchange_rate); // outstanding at the rate the document was issued
            $outstanding = Money::add($outstanding, $base);
            if ($doc->due_date && $doc->due_date->toDateString() < $today) {
                $overdue = Money::add($overdue, $base);
                $overdueCount++;
            }
        }

        return [
            'invoiced_month' => Money::round(Money::add('0', ...$issued()->whereDate('issue_date', '>=', $monthStart)->pluck('total_base')->all()), 3),
            'receipts_today' => Money::round(Money::add('0', ...Receipt::where('status', 'issued')->whereDate('receipt_date', $today)->pluck('amount_base')->all()), 3),
            'outstanding' => Money::round($outstanding, 3),
            'overdue' => Money::round($overdue, 3),
            'overdue_count' => $overdueCount,
            'overdue_list' => $open->filter(fn ($d) => $d->due_date && $d->due_date->toDateString() < $today)
                ->sortBy('due_date')->take(6)->values(),
            'recent_receipts' => Receipt::with('customer')->where('status', 'issued')->latest('id')->limit(5)->get(),
        ];
    }

    private function finance(string $today, string $monthStart): array
    {
        $balance = function (string $subtype) {
            $ids = Account::where('subtype', $subtype)->where('is_group', false)->pluck('id');
            $row = JournalLine::whereIn('account_id', $ids)->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();

            return Money::round(Money::sub((string) $row->d, (string) $row->c), 3);
        };

        // Income and expense movement for a date range (income: credit - debit; expense: debit - credit).
        $pl = function (string $from, string $to): array {
            $rows = JournalLine::query()
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->whereIn('accounts.type', [AccountType::Income->value, AccountType::Expense->value])
                ->whereDate('journal_lines.entry_date', '>=', $from)->whereDate('journal_lines.entry_date', '<=', $to)
                ->whereNotIn('journal_lines.journal_entry_id', fn ($q) => $q->select('id')->from('journal_entries')->where('voucher_type', 'closing'))
                ->groupBy('accounts.type')
                ->selectRaw('accounts.type t, SUM(journal_lines.debit) d, SUM(journal_lines.credit) c')->get()->keyBy('t');

            $income = isset($rows['income']) ? Money::sub((string) $rows['income']->c, (string) $rows['income']->d) : '0';
            $expense = isset($rows['expense']) ? Money::sub((string) $rows['expense']->d, (string) $rows['expense']->c) : '0';

            return ['income' => Money::round($income, 3), 'expense' => Money::round($expense, 3), 'profit' => Money::round(Money::sub($income, $expense), 3)];
        };

        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $m = now()->startOfMonth()->subMonthsNoOverflow($i);
            $months[] = ['label' => $m->format('M'), 'year' => $m->year] + $pl($m->toDateString(), $m->copy()->endOfMonth()->toDateString());
        }

        $payables = Account::where('subtype', 'payable')->where('is_group', false)->pluck('id');
        $p = JournalLine::whereIn('account_id', $payables)->selectRaw('COALESCE(SUM(debit),0) d, COALESCE(SUM(credit),0) c')->first();

        return [
            'cash' => $balance('cash'),
            'bank' => $balance('bank'),
            'today' => $pl($today, $today),
            'month' => $pl($monthStart, $today),
            'months' => $months,
            'supplier_outstanding' => Money::round(Money::sub((string) $p->c, (string) $p->d), 3),
            'has_postings' => JournalLine::exists(),
            // Phase 17: verification queue, upcoming supplier payments, credit purchases this month.
            'pending_verification' => \App\Domain\Accounting\Models\PostingRequest::where('status', 'pending')->count(),
            'upcoming_payments' => \App\Domain\Payables\Models\SupplierBill::with(['supplier', 'allocations'])
                ->whereIn('status', ['posted', 'partially_paid'])->whereDate('due_date', '<=', now()->addDays(14)->toDateString())
                ->orderBy('due_date')->limit(6)->get()
                ->map(fn ($b) => ['id' => $b->id, 'number' => $b->number, 'supplier' => $b->supplier->name, 'due' => $b->due_date,
                    'overdue' => $b->due_date->lt(now()->startOfDay()), 'amount' => "{$b->currency} {$b->outstanding()}"])->all(),
            'credit_purchases_month' => Money::round((string) \App\Domain\Billing\Models\SalesDocument::whereIn('type', ['invoice', 'debit_note'])
                ->whereNotIn('status', ['draft', 'void'])->whereBetween('issue_date', [$monthStart, $today])
                ->whereHas('customer', fn ($q) => $q->where('credit_enabled', true))->sum('total_base'), 3),
        ];
    }

    private function activity()
    {
        return AuditLog::with('user')->latest('id')->limit(8)->get();
    }

    /** @return list<array{label:string, url:string, icon:string}> */
    private function quickActions(User $user): array
    {
        $tenant = $this->context->getOrFail();
        $url = fn (string $resource, string $page = 'create') => $resource::getUrl($page, tenant: $tenant);
        $actions = [];

        if ($user->can('bookings.create')) {
            $actions[] = ['label' => 'New booking', 'url' => $url(\App\Filament\App\Resources\Bookings\BookingResource::class), 'icon' => 'heroicon-o-ticket'];
        }
        if ($user->can('invoices.create') && $this->modules->enabled(Module::Invoicing)) {
            $actions[] = ['label' => 'New invoice', 'url' => $url(\App\Filament\App\Resources\Invoices\InvoiceResource::class), 'icon' => 'heroicon-o-document-text'];
        }
        if ($user->can('receipts.create')) {
            $actions[] = ['label' => 'Record receipt', 'url' => $url(\App\Filament\App\Resources\Receipts\ReceiptResource::class), 'icon' => 'heroicon-o-banknotes'];
        }
        if ($user->can('customers.create')) {
            $actions[] = ['label' => 'New customer', 'url' => $url(\App\Filament\App\Resources\Customers\CustomerResource::class), 'icon' => 'heroicon-o-user-plus'];
        }
        if ($user->can('accounting.cash') && $this->modules->enabled(Module::Accounting)) {
            $actions[] = ['label' => 'Cash & bank entry', 'url' => \App\Filament\App\Pages\Books\CashBankEntryPage::getUrl(tenant: $tenant), 'icon' => 'heroicon-o-arrows-up-down'];
        }

        return $actions;
    }
}
