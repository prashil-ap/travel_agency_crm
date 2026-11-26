@php
    $d = $this->data();
    $t = $d['tenants'];
    $s = $d['subs'];
    $tenantUrl = fn ($tenant) => \App\Filament\Platform\Resources\Tenants\TenantResource::getUrl('view', ['record' => $tenant]);
@endphp

<x-filament-panels::page class="ds-dashboard">
    <div class="ds-dash-head">
        <div>
            <p class="ds-dash-head__eyebrow">{{ now()->format('l, j F Y') }} · Platform administration</p>
            <h1 class="ds-dash-head__title">Platform overview</h1>
        </div>
        <div class="ds-dash-actions">
            @if (\App\Filament\Platform\Resources\Tenants\TenantResource::canCreate())
                <a href="{{ \App\Filament\Platform\Resources\Tenants\TenantResource::getUrl('create') }}" class="ds-dash-action">
                    <x-filament::icon icon="heroicon-o-plus" class="ds-dash-action__icon" />New tenant
                </a>
            @endif
            <a href="{{ \App\Filament\Platform\Resources\Tenants\TenantResource::getUrl('index') }}" class="ds-dash-action">
                <x-filament::icon icon="heroicon-o-building-office-2" class="ds-dash-action__icon" />All tenants
            </a>
        </div>
    </div>

    <div class="ds-section-label">Tenants &amp; subscriptions</div>
    <div class="ds-metrics">
        <x-ds.metric :label="__('Tenants')" :value="$t['total']" :hint="$t['active'].' active · '.$t['suspended'].' suspended · '.$t['inactive'].' inactive'" />
        <x-ds.metric :label="__('Active subscriptions')" :value="$s['active']" :hint="$s['grace'].' in grace period'" />
        <x-ds.metric :label="__('Trials')" :value="$s['trial']" />
        <x-ds.metric :label="__('Expired / suspended')" :value="$s['expired'] + $s['suspended'] + $s['cancelled']"
            :hint="$s['expired'].' expired · '.$s['suspended'].' suspended · '.$s['cancelled'].' cancelled'"
            :tone="($s['expired'] + $s['suspended']) ? 'danger' : null" />
        <x-ds.metric :label="__('Monthly recurring revenue')"
            :value="$d['mrr'] ? collect($d['mrr'])->map(fn ($v, $c) => $c.' '.number_format((float) $v, 3))->implode(' · ') : 'OMR 0.000'"
            hint="Active and grace subscriptions; annual plans ÷ 12" />
        <x-ds.metric :label="__('Ending in 14 days')" :value="$d['expiring']" :tone="$d['expiring'] ? 'warning' : null" />
    </div>

    <div class="ds-grid-2">
        <x-ds.panel :title="__('Subscriptions needing attention')" :subtitle="__('Grace period, or ending within 14 days')" :flush="true">
            @if ($d['attention']->isEmpty())
                <x-ds.empty icon="heroicon-o-check-circle" :title="__('No subscriptions need attention')" />
            @else
                <table class="ds-report">
                    <thead><tr><th>{{ __('Tenant') }}</th><th>{{ __('Plan') }}</th><th>{{ __('Status') }}</th><th>{{ __('Ends') }}</th><th>{{ __('Grace until') }}</th></tr></thead>
                    <tbody>
                    @foreach ($d['attention'] as $sub)
                        <tr>
                            <td><a href="{{ $tenantUrl($sub->tenant) }}">{{ $sub->tenant->name }}</a></td>
                            <td>{{ $sub->plan->name }}</td>
                            <td><x-ds.status :tone="match ($sub->status->value) { 'grace' => 'warning', 'trial' => 'info', default => 'success' }">{{ $sub->status->label() }}</x-ds.status></td>
                            <td class="ds-num">{{ $sub->ends_at?->format('j M Y') }} <span class="ds-muted">{{ $sub->ends_at?->diffForHumans() }}</span></td>
                            <td class="ds-num">{{ $sub->grace_ends_at?->format('j M Y') ?? '–' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </x-ds.panel>

        <x-ds.panel :title="__('Platform health')" :subtitle="__('Background job queue')">
            <div class="ds-metrics" style="border:none">
                <x-ds.metric :label="__('Pending jobs')" :value="$d['health']['pending_jobs'] ?? 'n/a'" />
                <x-ds.metric :label="__('Failed jobs')" :value="$d['health']['failed_jobs'] ?? 'n/a'" :tone="($d['health']['failed_jobs'] ?? 0) > 0 ? 'danger' : 'success'" />
            </div>
        </x-ds.panel>
    </div>

    @if ($d['activity']->isNotEmpty())
        <x-ds.panel :title="__('Recent platform activity')" :href="\App\Filament\Platform\Resources\AuditLogs\AuditLogResource::getUrl('index')" :flush="true">
            <ul class="ds-activity">
                @foreach ($d['activity'] as $log)
                    <li>
                        <span class="ds-activity__what">{{ str($log->action)->replace(['.', '_'], ' ')->ucfirst() }}@if ($log->tenant)<span class="ds-muted"> · {{ $log->tenant->name }}</span>@endif</span>
                        <span class="ds-muted">{{ $log->user?->name ?? 'System' }}</span>
                        <time class="ds-muted ds-num">{{ $log->created_at->diffForHumans() }}</time>
                    </li>
                @endforeach
            </ul>
        </x-ds.panel>
    @endif
</x-filament-panels::page>
