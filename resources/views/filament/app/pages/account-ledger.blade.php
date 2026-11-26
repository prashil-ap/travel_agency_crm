<x-filament-panels::page>
    <form wire:submit="run" class="space-y-4">
        {{ $this->form }}
        <x-filament::button type="submit" icon="heroicon-o-magnifying-glass">Show ledger</x-filament::button>
    </form>

    @if ($ledger)
        <x-filament::section :heading="$ledger['account']" :description="'Balances shown on the account\'s normal ('.$ledger['normal'].') side.'">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left dark:border-white/10">
                        <th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Type') }}</th><th class="py-2 pe-3">{{ __('Narration') }}</th>
                        <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 pe-3 text-end">{{ __('Credit') }}</th><th class="py-2 text-end">{{ __('Balance') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="border-b border-gray-100 font-medium dark:border-white/5">
                        <td colspan="6" class="py-2">Opening balance</td><td class="py-2 text-end">{{ $ledger['opening'] }}</td>
                    </tr>
                    @forelse ($ledger['lines'] as $l)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="py-1.5 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($l['date'])->format('d M Y') }}</td>
                            <td class="py-1.5 pe-3 font-mono">
                                <a class="text-primary-600 hover:underline" href="{{ \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $l['journal_entry_id']]) }}">{{ $l['number'] }}</a>
                            </td>
                            <td class="py-1.5 pe-3 text-gray-500">{{ $l['voucher_type'] }}</td>
                            <td class="py-1.5 pe-3">{{ $l['narration'] }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ (float) $l['debit'] ? $l['debit'] : '' }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ (float) $l['credit'] ? $l['credit'] : '' }}</td>
                            <td class="py-1.5 text-end">{{ $l['balance'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="py-4 text-center text-gray-500">No postings in this period.</td></tr>
                    @endforelse
                    <tr class="font-semibold">
                        <td colspan="4" class="py-2">Totals / closing balance</td>
                        <td class="py-2 pe-3 text-end">{{ $ledger['debit_total'] }}</td>
                        <td class="py-2 pe-3 text-end">{{ $ledger['credit_total'] }}</td>
                        <td class="py-2 text-end">{{ $ledger['closing'] }}</td>
                    </tr>
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
