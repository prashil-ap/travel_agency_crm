{{-- Brand panel on the sign-in screen (desktop only). Static copy: no figures, no fake data. --}}
<aside class="ds-auth-aside" aria-hidden="true">
    <div style="color:#fff">@include('filament.shared.brand', ['variant' => $variant])</div>

    <div style="position:relative;z-index:1">
        @if ($variant === 'platform')
            <h2>{{ __('Run the platform that runs travel agencies.') }}</h2>
            <ul>
                <li>Tenants, plans and subscriptions</li>
                <li>Module entitlements and usage limits</li>
                <li>Full platform audit trail</li>
            </ul>
        @else
            <h2>{{ __('Bookings, billing and the books, in one place.') }}</h2>
            <ul>
                <li>Tickets, hotels, visas and packages</li>
                <li>Invoices, receipts and customer credit</li>
                <li>Double-entry accounting with Day Book, Cash Book and ledgers</li>
            </ul>
        @endif
    </div>

    <p style="position:relative;z-index:1;font-size:.75rem;color:var(--ds-sidebar-group)">Built for Oman and GCC travel agencies</p>
</aside>
