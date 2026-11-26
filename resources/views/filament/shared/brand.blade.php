{{-- Wordmark used in the sidebar and sign-in screen. Inherits colour from its container. --}}
<span class="ds-brand" style="display:inline-flex;align-items:center;gap:.625rem;line-height:1">
    <svg width="26" height="26" viewBox="0 0 32 32" fill="none" aria-hidden="true" style="flex:none">
        <rect width="32" height="32" rx="7" fill="#168C83"/>
        <path d="M7 19.5 25 11l-5.2 12.8-3.6-4.6L7 19.5Z" fill="#fff"/>
        <path d="M16.2 19.2 25 11" stroke="#0E5E58" stroke-width="1.4" stroke-linecap="round"/>
    </svg>
    <span style="display:flex;flex-direction:column;gap:.15rem">
        <span style="font-weight:650;font-size:.9375rem;letter-spacing:-.01em">{{ $variant === 'platform' ? 'Travel SaaS' : 'Travel Agency Suite' }}</span>
        <span style="font-size:.625rem;font-weight:500;letter-spacing:.09em;text-transform:uppercase;opacity:.6">
            {{ $variant === 'platform' ? 'Platform administration' : 'Operations & accounting' }}
        </span>
    </span>
</span>
