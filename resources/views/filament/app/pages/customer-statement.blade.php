<x-filament-panels::page>
    <form wire:submit="run" class="space-y-4">
        {{ $this->form }}
        <x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Show statement</x-filament::button>
    </form>

    @if ($statement)
        <x-filament::section :heading="$statement['customer']" :description="'Statement in '.$statement['currency'].' from '.$statement['from'].' to '.$statement['to']">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 text-left dark:border-white/10">
                            <th class="py-2 pe-3">{{ __('Date') }}</th>
                            <th class="py-2 pe-3">{{ __('Type') }}</th>
                            <th class="py-2 pe-3">{{ __('Number') }}</th>
                            <th class="py-2 pe-3">{{ __('Reference') }}</th>
                            <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th>
                            <th class="py-2 pe-3 text-end">{{ __('Credit') }}</th>
                            <th class="py-2 text-end">{{ __('Balance') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="border-b border-gray-100 font-medium dark:border-white/5">
                            <td class="py-2 pe-3" colspan="6">Opening balance</td>
                            <td class="py-2 text-end">{{ $statement['opening'] }}</td>
                        </tr>
                        @forelse ($statement['lines'] as $line)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-2 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($line['date'])->format('d M Y') }}</td>
                                <td class="py-2 pe-3">{{ $line['type'] }}</td>
                                <td class="py-2 pe-3 font-mono">{{ $line['number'] }}</td>
                                <td class="py-2 pe-3">{{ $line['description'] }}</td>
                                <td class="py-2 pe-3 text-end">{{ (float) $line['debit'] ? $line['debit'] : '' }}</td>
                                <td class="py-2 pe-3 text-end">{{ (float) $line['credit'] ? $line['credit'] : '' }}</td>
                                <td class="py-2 text-end">{{ $line['balance'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="py-4 text-center text-gray-500">No transactions in this period.</td></tr>
                        @endforelse
                        <tr class="font-semibold">
                            <td class="py-2 pe-3" colspan="6">Closing balance (amount due; negative = customer credit)</td>
                            <td class="py-2 text-end">{{ $statement['closing'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
