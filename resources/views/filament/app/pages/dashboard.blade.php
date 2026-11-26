@php
    $d = $this->data();
    $cur = $d['currency'];
    $m = fn ($v) => number_format((float) $v, 3);
    $tenant = filament()->getTenant();
    $bookingUrl = fn ($b) => \App\Filament\App\Resources\Bookings\BookingResource::getUrl('view', ['record' => $b]);
    $order = $d['focus'] === 'finance' ? ['finance', 'sales', 'operations'] : ['operations', 'sales', 'finance'];
@endphp

<x-filament-panels::page class="ds-dashboard">
    {{-- Header --}}
    <div class="ds-dash-head">
        <div>
            <p class="ds-dash-head__eyebrow">{{ now($tenant->timezone)->translatedFormat('l, j F Y') }} · {{ $tenant->name }}</p>
            <h1 class="ds-dash-head__title">{{ $this->greeting() }}, {{ str(auth()->user()->name)->before(' ') }}</h1>
        </div>
        @if ($d['actions'])
            <div class="ds-dash-actions">
                @foreach ($d['actions'] as $a)
                    <a href="{{ $a['url'] }}" class="ds-dash-action">
                        <x-filament::icon :icon="$a['icon']" class="ds-dash-action__icon" />{{ __($a['label']) }}
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    @foreach ($order as $section)
        {{-- ================================================= OPERATIONS --}}
        @if ($section === 'operations' && $d['operations'])
            @php $o = $d['operations']; @endphp
            <div class="ds-section-label">{{ __('Travel operations') }}</div>
            <div class="ds-metrics">
                <x-ds.metric :label="__('Bookings today')" :value="$o['bookings_today']" :hint="__(':count bookings in total', ['count' => $o['bookings_total']])" />
                <x-ds.metric :label="__('Tickets this month')" :value="$o['tickets_month']" />
                <x-ds.metric :label="__('Ticket sales this month')" :value="$cur.' '.$m($o['ticket_sales_month'])" :hint="__('Selling price, excluding void and reissued tickets')" />
                @if ($d['services'])
                    <x-ds.metric :label="__('Services awaiting confirmation')" :value="$d['services']['pending']" :tone="$d['services']['pending'] ? 'warning' : null" />
                @endif
            </div>

            <div class="ds-grid-2">
                <x-ds.panel :title="__('Upcoming departures')" :subtitle="__('Next 7 days, issued tickets')" :flush="true">
                    @if ($o['departures']->isEmpty())
                        <x-ds.empty icon="heroicon-o-paper-airplane" :title="__('No departures in the next 7 days')" />
                    @else
                        <table class="ds-report">
                            <thead><tr><th>{{ __('Departs') }}</th><th>{{ __('Flight') }}</th><th>{{ __('Route') }}</th><th>{{ __('Passenger') }}</th><th>{{ __('Booking') }}</th></tr></thead>
                            <tbody>
                            @foreach ($o['departures'] as $s)
                                <tr>
                                    <td class="ds-num">{{ $s->departure_at->format('D j M, H:i') }}</td>
                                    <td>{{ $s->airline?->iata_code }}{{ $s->flight_number }}</td>
                                    <td>{{ $s->departureAirport->iata_code }} → {{ $s->arrivalAirport->iata_code }}</td>
                                    <td>{{ $s->ticket->passenger->ticketName() }}</td>
                                    <td><a href="{{ $bookingUrl($s->ticket->booking) }}">{{ $s->ticket->booking->reference }}</a></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-ds.panel>

                <x-ds.panel :title="__('Recent bookings')" :href="\App\Filament\App\Resources\Bookings\BookingResource::getUrl('index')" :flush="true">
                    @if ($o['recent_bookings']->isEmpty())
                        <x-ds.empty icon="heroicon-o-ticket" :title="__('No bookings yet')" />
                    @else
                        <table class="ds-report">
                            <thead><tr><th>{{ __('Reference') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Date') }}</th><th class="num">{{ __('Tickets') }}</th><th>{{ __('Status') }}</th></tr></thead>
                            <tbody>
                            @foreach ($o['recent_bookings'] as $b)
                                <tr>
                                    <td><a href="{{ $bookingUrl($b) }}">{{ $b->reference }}</a>@if($b->pnr)<span class="ds-muted"> · {{ $b->pnr }}</span>@endif</td>
                                    <td>{{ str($b->customer->name)->limit(26) }}</td>
                                    <td class="ds-num">{{ $b->booking_date->format('j M') }}</td>
                                    <td class="num">{{ $b->tickets_count }}</td>
                                    <td><x-ds.status :tone="match ($b->status->value) { 'ticketed' => 'success', 'partially_cancelled' => 'warning', 'cancelled' => 'danger', default => 'neutral' }">{{ $b->status->label() }}</x-ds.status></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-ds.panel>
            </div>

            <div class="ds-grid-2">
                @if ($d['services'])
                    <x-ds.panel :title="__('Upcoming services')" :subtitle="__('Hotels, visas, packages and transfers in the next 14 days')" :flush="true">
                        @if ($d['services']['upcoming']->isEmpty())
                            <x-ds.empty icon="heroicon-o-calendar" :title="__('Nothing scheduled in the next 14 days')" />
                        @else
                            <table class="ds-report">
                                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Reference') }}</th><th>{{ __('Service') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Status') }}</th></tr></thead>
                                <tbody>
                                @foreach ($d['services']['upcoming'] as $s)
                                    <tr>
                                        <td class="ds-num">{{ $s->service_date->format('D j M') }}</td>
                                        <td>{{ $s->reference }}</td>
                                        <td>{{ \App\Domain\TravelServices\ServiceTypes::get($s->module)->label }}</td>
                                        <td>{{ str($s->customer->name)->limit(22) }}</td>
                                        <td><x-ds.status :tone="$s->status->value === 'confirmed' ? 'info' : 'warning'">{{ $s->status->label() }}</x-ds.status></td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        @endif
                    </x-ds.panel>
                @endif

                <x-ds.panel :title="__('Recent cancellations')" :subtitle="__('Last 30 days')" :flush="true">
                    @if ($o['cancellations']->isEmpty())
                        <x-ds.empty icon="heroicon-o-check-circle" :title="__('No cancellations in the last 30 days')" />
                    @else
                        <table class="ds-report">
                            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Ticket') }}</th><th>{{ __('Booking') }}</th><th class="num">{{ __('Customer charge') }}</th><th class="num">{{ __('Supplier charge') }}</th></tr></thead>
                            <tbody>
                            @foreach ($o['cancellations'] as $e)
                                <tr>
                                    <td class="ds-num">{{ $e->created_at->format('j M') }}</td>
                                    <td class="ds-num">{{ $e->ticket->ticket_number }}</td>
                                    <td><a href="{{ $bookingUrl($e->ticket->booking) }}">{{ $e->ticket->booking->reference }}</a></td>
                                    <td class="num">{{ (float) $e->customer_charge_base ? $m($e->customer_charge_base) : '–' }}</td>
                                    <td class="num">{{ (float) $e->supplier_charge_base ? $m($e->supplier_charge_base) : '–' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-ds.panel>
            </div>
        @endif

        {{-- ================================================= SALES --}}
        @if ($section === 'sales' && $d['sales'])
            @php $s = $d['sales']; @endphp
            <div class="ds-section-label">{{ __('Sales & receivables') }}</div>
            <div class="ds-metrics">
                <x-ds.metric :label="__('Invoiced this month')" :value="$cur.' '.$m($s['invoiced_month'])" :hint="__('Issued invoices and debit notes')" />
                <x-ds.metric :label="__('Received today')" :value="$cur.' '.$m($s['receipts_today'])" />
                <x-ds.metric :label="__('Customer outstanding')" :value="$cur.' '.$m($s['outstanding'])" :href="\App\Filament\App\Resources\Invoices\InvoiceResource::getUrl('index')" />
                <x-ds.metric :label="__('Overdue')" :value="$cur.' '.$m($s['overdue'])" :hint="$s['overdue_count'].' '.str('document')->plural($s['overdue_count']).' past due'" :tone="$s['overdue_count'] ? 'danger' : null" />
            </div>

            <div class="ds-grid-2">
                <x-ds.panel :title="__('Overdue invoices')" :subtitle="__('Oldest due date first')" :flush="true">
                    @if ($s['overdue_list']->isEmpty())
                        <x-ds.empty icon="heroicon-o-check-circle" :title="__('No overdue invoices')" />
                    @else
                        <table class="ds-report">
                            <thead><tr><th>{{ __('Invoice') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Due') }}</th><th class="num">{{ __('Outstanding') }}</th></tr></thead>
                            <tbody>
                            @foreach ($s['overdue_list'] as $inv)
                                <tr>
                                    <td><a href="{{ \App\Filament\App\Resources\Invoices\InvoiceResource::getUrl('view', ['record' => $inv]) }}">{{ $inv->number }}</a></td>
                                    <td>{{ str($inv->customer->name)->limit(24) }}</td>
                                    <td class="ds-num neg">{{ $inv->due_date->format('j M') }} <span class="ds-muted">({{ (int) $inv->due_date->diffInDays(now()) }}d)</span></td>
                                    <td class="num">{{ $inv->currency }} {{ $inv->outstanding() }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-ds.panel>

                <x-ds.panel :title="__('Recent receipts')" :href="\App\Filament\App\Resources\Receipts\ReceiptResource::canViewAny() ? \App\Filament\App\Resources\Receipts\ReceiptResource::getUrl('index') : null" :flush="true">
                    @if ($s['recent_receipts']->isEmpty())
                        <x-ds.empty icon="heroicon-o-banknotes" :title="__('No receipts yet')" />
                    @else
                        <table class="ds-report">
                            <thead><tr><th>{{ __('Receipt') }}</th><th>{{ __('Customer') }}</th><th>{{ __('Method') }}</th><th class="num">{{ __('Amount') }}</th></tr></thead>
                            <tbody>
                            @foreach ($s['recent_receipts'] as $r)
                                <tr>
                                    <td class="ds-num">{{ $r->number }}</td>
                                    <td>{{ str($r->customer->name)->limit(24) }}</td>
                                    <td>{{ $r->method->label() }}</td>
                                    <td class="num">{{ $r->currency }} {{ $r->amount }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </x-ds.panel>
            </div>
        @endif

        {{-- ================================================= FINANCE --}}
        @if ($section === 'finance' && $d['finance'])
            @php $f = $d['finance']; $max = max(1, ...array_map(fn ($x) => max((float) $x['income'], (float) $x['expense']), $f['months'])); @endphp
            <div class="ds-section-label">{{ __('Finance') }} <span class="ds-muted">· {{ __('from the ledger') }}</span></div>
            <div class="ds-metrics">
                <x-ds.metric :label="__('Cash balance')" :value="$cur.' '.$m($f['cash'])" :href="\App\Filament\App\Pages\Books\CashBookPage::getUrl()" />
                <x-ds.metric :label="__('Bank balance')" :value="$cur.' '.$m($f['bank'])" :href="\App\Filament\App\Pages\Books\BankBookPage::getUrl()" />
                <x-ds.metric :label="__('Income today')" :value="$cur.' '.$m($f['today']['income'])" :hint="'Expenses '.$m($f['today']['expense'])" />
                <x-ds.metric :label="__('Profit this month')" :value="$cur.' '.$m($f['month']['profit'])" :hint="'Income '.$m($f['month']['income']).' · Expenses '.$m($f['month']['expense'])" :tone="(float) $f['month']['profit'] < 0 ? 'danger' : null" />
                <x-ds.metric :label="__('Supplier outstanding')" :value="$cur.' '.$m($f['supplier_outstanding'])" />
                <x-ds.metric :label="__('Credit purchases this month')" :value="$cur.' '.$m($f['credit_purchases_month'])" :hint="__('Invoices issued to credit customers')" />
                @can('accounting.verify')
                    <x-ds.metric :label="__('Pending verification')" :value="$f['pending_verification']" :tone="$f['pending_verification'] ? 'warning' : null"
                        :href="\App\Filament\App\Resources\Verification\VerificationResource::getUrl('index')" :hint="__('Entries waiting for approval')" />
                @endcan
            </div>

            <x-ds.panel :title="__('Upcoming supplier payments')" :subtitle="__('Open bills due in the next 14 days (and overdue)')" :flush="true">
                @forelse ($f['upcoming_payments'] as $p)
                    <a href="{{ \App\Filament\App\Resources\SupplierBills\SupplierBillResource::getUrl('view', ['record' => $p['id']]) }}" class="flex items-center justify-between gap-3 border-b border-gray-100 px-4 py-2.5 text-sm hover:bg-gray-50">
                        <span><span class="font-medium">{{ $p['supplier'] }}</span> <span class="text-gray-500">· {{ $p['number'] }}</span></span>
                        <span class="flex items-center gap-3">
                            <x-ds.status :tone="$p['overdue'] ? 'danger' : 'warning'">{{ $p['overdue'] ? 'Overdue' : 'Due' }} {{ $p['due']->format('d M') }}</x-ds.status>
                            <span class="ds-num font-medium">{{ $p['amount'] }}</span>
                        </span>
                    </a>
                @empty
                    <x-ds.empty icon="heroicon-o-check-circle" :title="__('Nothing due')" :text="__('No supplier bills are due in the next 14 days.')" />
                @endforelse
            </x-ds.panel>

            <x-ds.panel :title="__('Income and expenses')" :subtitle="__('Last six months, posted entries only')">
                @if (! $f['has_postings'])
                    <x-ds.empty icon="heroicon-o-book-open" :title="__('No accounting entries yet')"
                        :text="__('Figures appear once transactions are posted to the ledger (cash & bank entries, journals and, from Phase 14, invoices and receipts).')" />
                @else
                    <div class="ds-bars" role="img" aria-label="Monthly income and expenses">
                        @foreach ($f['months'] as $mo)
                            <div class="ds-bars__col">
                                <div class="ds-bars__pair">
                                    <span class="ds-bars__bar ds-bars__bar--in" style="height: {{ max(2, round((float) $mo['income'] / $max * 100)) }}%" title="Income {{ $m($mo['income']) }}"></span>
                                    <span class="ds-bars__bar ds-bars__bar--out" style="height: {{ max(2, round((float) $mo['expense'] / $max * 100)) }}%" title="Expenses {{ $m($mo['expense']) }}"></span>
                                </div>
                                <span class="ds-bars__label">{{ $mo['label'] }}</span>
                                <span class="ds-bars__value ds-num {{ (float) $mo['profit'] < 0 ? 'neg' : '' }}">{{ $m($mo['profit']) }}</span>
                            </div>
                        @endforeach
                    </div>
                    <div class="ds-legend"><span class="ds-legend__in">Income</span><span class="ds-legend__out">Expenses</span><span class="ds-muted">Figure below each month = profit</span></div>
                @endif
            </x-ds.panel>
        @endif
    @endforeach

    {{-- ================================================= ACTIVITY --}}
    @if ($d['activity'] && $d['activity']->isNotEmpty())
        <x-ds.panel :title="__('Recent activity')" :subtitle="__('From the audit trail')" :flush="true">
            <ul class="ds-activity">
                @foreach ($d['activity'] as $log)
                    <li>
                        <span class="ds-activity__what">{{ str($log->action)->replace(['.', '_'], ' ')->ucfirst() }}</span>
                        <span class="ds-muted">{{ $log->user?->name ?? 'System' }}</span>
                        <time class="ds-muted ds-num" datetime="{{ $log->created_at->toIso8601String() }}">{{ $log->created_at->diffForHumans() }}</time>
                    </li>
                @endforeach
            </ul>
        </x-ds.panel>
    @endif

    @if (! $d['operations'] && ! $d['sales'] && ! $d['finance'])
        <x-ds.empty icon="heroicon-o-lock-closed" :title="__('Nothing to show yet')" :text="__('Your role does not include any dashboard sections. Ask your organisation admin if you need access.')" />
    @endif
</x-filament-panels::page>
