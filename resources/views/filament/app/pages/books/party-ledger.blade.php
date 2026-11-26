@php $voucherUrl = fn ($id) => \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $id]); @endphp
<x-filament-panels::page>
    @include('filament.app.pages.books._filters')

    @if ($report)
        <x-filament::section :heading="$report['party']"
            :description="$report['kind'] === 'customer' ? 'Positive balance = amount the customer owes; negative = customer credit / advance.' : 'Positive balance = amount owed to the supplier; negative = advance paid to the supplier.'">
            <table class="w-full text-sm">
                <thead><tr class="border-b border-gray-200 text-left dark:border-white/10">
                    <th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Type') }}</th><th class="py-2 pe-3">{{ __('Account') }}</th><th class="py-2 pe-3">{{ __('Narration') }}</th>
                    <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 pe-3 text-end">{{ __('Credit') }}</th><th class="py-2 text-end">{{ __('Balance') }}</th>
                </tr></thead>
                <tbody>
                    <tr class="font-medium"><td colspan="7" class="py-1.5">Opening balance</td><td class="py-1.5 text-end">{{ $report['opening'] }}</td></tr>
                    @forelse ($report['lines'] as $l)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="py-1.5 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($l['date'])->format('d M Y') }}</td>
                            <td class="py-1.5 pe-3 font-mono"><a class="text-primary-600 hover:underline" href="{{ $voucherUrl($l['journal_entry_id']) }}">{{ $l['number'] }}</a></td>
                            <td class="py-1.5 pe-3">{{ $l['type'] }}</td>
                            <td class="py-1.5 pe-3 text-gray-600">{{ $l['account'] }}</td>
                            <td class="py-1.5 pe-3">{{ $l['narration'] }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ (float) $l['debit'] ? $l['debit'] : '' }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ (float) $l['credit'] ? $l['credit'] : '' }}</td>
                            <td class="py-1.5 text-end">{{ $l['balance'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-4 text-center text-gray-500">No ledger entries in this period.</td></tr>
                    @endforelse
                    <tr class="font-semibold">
                        <td colspan="5" class="py-2">Totals / outstanding balance</td>
                        <td class="py-2 pe-3 text-end">{{ $report['debit_total'] }}</td>
                        <td class="py-2 pe-3 text-end">{{ $report['credit_total'] }}</td>
                        <td class="py-2 text-end">{{ $report['closing'] }}</td>
                    </tr>
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
