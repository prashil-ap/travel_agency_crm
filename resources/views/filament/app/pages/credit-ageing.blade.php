<x-filament-panels::page>
    <form wire:submit="run" class="flex items-end gap-4">
        <div class="grow">{{ $this->form }}</div>
        <x-filament::button type="submit" icon="heroicon-o-arrow-path">Refresh</x-filament::button>
    </form>

    @if ($report)
        @php $buckets = \App\Domain\Parties\Services\AgeingService::buckets(); @endphp
        <x-filament::section
            :heading="$report['side'] === 'suppliers' ? 'Supplier payables' : 'Customer receivables'"
            :description="'Outstanding by days past due, as at '.\Illuminate\Support\Carbon::parse($report['as_at'])->format('d M Y').'. Base currency.'">
            <div class="overflow-x-auto">
                <table class="ds-report w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left">
                            <th class="py-2 pe-3">{{ $report['side'] === 'suppliers' ? __('Supplier') : __('Customer') }}</th>
                            @foreach ($buckets as $label)
                                <th class="py-2 pe-3 text-end">{{ $label }}</th>
                            @endforeach
                            <th class="py-2 text-end">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['rows'] as $row)
                            <tr class="border-b border-gray-100">
                                <td class="py-1.5 pe-3">{{ $row['name'] }} <span class="text-gray-500">({{ $row['code'] }})</span></td>
                                @foreach (array_keys($buckets) as $k)
                                    <td class="py-1.5 pe-3 text-end {{ (float) $row[$k] && $k !== 'current' ? ($k === 'over' ? 'text-danger-600 font-medium' : 'text-warning-600') : '' }}">{{ (float) $row[$k] ? $row[$k] : '' }}</td>
                                @endforeach
                                <td class="py-1.5 text-end font-medium">{{ $row['total'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($buckets) + 2 }}" class="py-6 text-center text-gray-500">Nothing outstanding.</td></tr>
                        @endforelse
                        @if ($report['rows'])
                            <tr class="font-semibold">
                                <td class="py-2 pe-3">Total</td>
                                @foreach (array_keys($buckets) as $k)
                                    <td class="py-2 pe-3 text-end">{{ $report['totals'][$k] }}</td>
                                @endforeach
                                <td class="py-2 text-end">{{ $report['totals']['total'] }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
