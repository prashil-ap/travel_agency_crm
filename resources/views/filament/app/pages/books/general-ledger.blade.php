@php $voucherUrl = fn ($id) => \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $id]); @endphp
<x-filament-panels::page>
    @include('filament.app.pages.books._filters')

    @if ($report)
        @forelse ($report['sections'] as $s)
            <x-filament::section :heading="$s['account']" :description="'Balance shown on the normal side ('.$s['normal'].')'" collapsible>
                <table class="w-full text-sm">
                    <thead><tr class="border-b border-gray-200 text-left dark:border-white/10">
                        <th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Narration') }}</th>
                        <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 pe-3 text-end">{{ __('Credit') }}</th><th class="py-2 text-end">{{ __('Balance') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr class="font-medium"><td colspan="5" class="py-1.5">Opening balance</td><td class="py-1.5 text-end">{{ $s['opening'] }}</td></tr>
                        @foreach ($s['lines'] as $l)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-1.5 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($l['date'])->format('d M Y') }}</td>
                                <td class="py-1.5 pe-3 font-mono"><a class="text-primary-600 hover:underline" href="{{ $voucherUrl($l['journal_entry_id']) }}">{{ $l['number'] }}</a></td>
                                <td class="py-1.5 pe-3">{{ $l['narration'] }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ (float) $l['debit'] ? $l['debit'] : '' }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ (float) $l['credit'] ? $l['credit'] : '' }}</td>
                                <td class="py-1.5 text-end">{{ $l['balance'] }}</td>
                            </tr>
                        @endforeach
                        <tr class="font-semibold">
                            <td colspan="3" class="py-1.5">Totals / closing balance</td>
                            <td class="py-1.5 pe-3 text-end">{{ $s['debit_total'] }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ $s['credit_total'] }}</td>
                            <td class="py-1.5 text-end">{{ $s['closing'] }}</td>
                        </tr>
                    </tbody>
                </table>
            </x-filament::section>
        @empty
            <x-filament::section><p class="text-sm text-gray-500">No postings in this period.</p></x-filament::section>
        @endforelse
    @endif
</x-filament-panels::page>
