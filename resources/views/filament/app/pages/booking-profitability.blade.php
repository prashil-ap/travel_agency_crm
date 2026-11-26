<x-filament-panels::page>
    <form wire:submit="run" class="flex items-end gap-4">
        <div class="grow">{{ $this->form }}</div>
        <x-filament::button type="submit" icon="heroicon-o-arrow-path">Refresh</x-filament::button>
    </form>

    @if ($report)
        @php $t = $report['totals']; @endphp
        <div class="ds-metrics">
            <x-ds.metric :label="__('Revenue')" :value="$t['revenue']" />
            <x-ds.metric :label="__('Cost')" :value="$t['cost']" />
            <x-ds.metric :label="__('Profit')" :value="$t['profit']" :hint="$t['margin'] !== null ? $t['margin'].'% margin' : null" />
            <x-ds.metric :label="__('Not yet invoiced')" :value="$t['not_invoiced']" />
        </div>

        <x-filament::section :heading="__('Bookings')" :description="__('Base currency. Revenue = selling prices + customer charges − customer refunds; cost = purchase costs + supplier charges − supplier refunds.')">
            <div class="overflow-x-auto">
                <table class="ds-report w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left">
                            <th class="py-2 pe-3">{{ __('Booking') }}</th><th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Customer') }}</th>
                            <th class="py-2 pe-3 text-end">{{ __('Revenue') }}</th><th class="py-2 pe-3 text-end">{{ __('Cost') }}</th>
                            <th class="py-2 pe-3 text-end">{{ __('Profit') }}</th><th class="py-2 pe-3 text-end">{{ __('Margin') }}</th>
                            <th class="py-2 pe-3 text-end">{{ __('Not invoiced') }}</th><th class="py-2 text-end">{{ __('Posted') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['rows'] as $row)
                            <tr class="border-b border-gray-100">
                                <td class="py-1.5 pe-3">
                                    <a class="text-primary-600 hover:underline" href="{{ \App\Filament\App\Resources\Bookings\BookingResource::getUrl('view', ['record' => $row['id']]) }}">{{ $row['reference'] }}</a>
                                    @if ($row['pnr']) <span class="text-gray-500">· {{ $row['pnr'] }}</span> @endif
                                </td>
                                <td class="py-1.5 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d M Y') }}</td>
                                <td class="py-1.5 pe-3">{{ $row['customer'] }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ $row['revenue'] }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ $row['cost'] }}</td>
                                <td class="py-1.5 pe-3 text-end font-medium {{ str_starts_with($row['profit'], '-') ? 'text-danger-600' : '' }}">{{ $row['profit'] }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ $row['margin'] !== null ? $row['margin'].'%' : '' }}</td>
                                <td class="py-1.5 pe-3 text-end {{ (float) $row['not_invoiced'] ? 'text-warning-600' : '' }}">{{ (float) $row['not_invoiced'] ? $row['not_invoiced'] : '' }}</td>
                                <td class="py-1.5 text-end">{{ $row['posted'] }}/{{ $row['tickets'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="9" class="py-6 text-center text-gray-500">No ticketed bookings in this period.</td></tr>
                        @endforelse
                        @if ($report['rows'])
                            <tr class="font-semibold">
                                <td class="py-2 pe-3" colspan="3">Total</td>
                                <td class="py-2 pe-3 text-end">{{ $t['revenue'] }}</td><td class="py-2 pe-3 text-end">{{ $t['cost'] }}</td>
                                <td class="py-2 pe-3 text-end">{{ $t['profit'] }}</td><td class="py-2 pe-3 text-end">{{ $t['margin'] !== null ? $t['margin'].'%' : '' }}</td>
                                <td class="py-2 pe-3 text-end">{{ $t['not_invoiced'] }}</td><td class="py-2 text-end">{{ $t['posted'] }}/{{ $t['tickets'] }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
