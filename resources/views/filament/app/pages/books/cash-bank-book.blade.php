@php $voucherUrl = fn ($id) => \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $id]); @endphp
<x-filament-panels::page>
    @include('filament.app.pages.books._filters')

    @if (! $report)
        <x-filament::section>
            <p class="text-sm text-gray-500">No {{ $this->data['account_id'] ? '' : 'cash/bank account is set up yet. Add one in the chart of accounts with the Cash or Bank subtype. ' }}Choose an account and period.</p>
        </x-filament::section>
    @else
        <x-filament::section :heading="$report['account']" :description="$report['currency'] ? 'Amounts in base currency; account held in '.$report['currency'] : null">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left dark:border-white/10">
                        <th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Particulars') }}</th><th class="py-2 pe-3">{{ __('Narration') }}</th>
                        <th class="py-2 pe-3 text-end">{{ __('Receipts') }}</th><th class="py-2 pe-3 text-end">{{ __('Payments') }}</th><th class="py-2 text-end">{{ __('Balance') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="font-medium"><td colspan="5" class="py-2">Opening balance</td><td class="py-2 text-end">{{ $report['opening'] }}</td></tr>
                    @forelse ($report['days'] as $day)
                        <tr class="border-t border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                            <td colspan="6" class="py-1.5 font-semibold">{{ \Illuminate\Support\Carbon::parse($day['date'])->format('l, d M Y') }}</td>
                        </tr>
                        @foreach ($day['rows'] as $r)
                            <tr class="border-b border-gray-100 dark:border-white/5">
                                <td class="py-1.5 pe-3 font-mono"><a class="text-primary-600 hover:underline" href="{{ $voucherUrl($r['journal_entry_id']) }}">{{ $r['number'] }}</a>
                                    @if ($r['is_transfer'])<x-filament::badge color="gray" class="ms-1 inline-flex">Transfer</x-filament::badge>@endif</td>
                                <td class="py-1.5 pe-3">{{ $r['particulars'] }}</td>
                                <td class="py-1.5 pe-3 text-gray-600">{{ $r['narration'] }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ (float) $r['receipt'] ? $r['receipt'] : '' }}</td>
                                <td class="py-1.5 pe-3 text-end">{{ (float) $r['payment'] ? $r['payment'] : '' }}</td>
                                <td class="py-1.5 text-end">{{ $r['balance'] }}</td>
                            </tr>
                        @endforeach
                        <tr class="text-gray-600">
                            <td colspan="3" class="py-1.5 text-end">Day total</td>
                            <td class="py-1.5 pe-3 text-end">{{ $day['receipts'] }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ $day['payments'] }}</td>
                            <td class="py-1.5 text-end font-medium">{{ $day['closing'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-4 text-center text-gray-500">No movements in this period.</td></tr>
                    @endforelse
                    <tr class="border-t-2 border-gray-300 font-semibold dark:border-white/20">
                        <td colspan="3" class="py-2">Period totals / closing balance</td>
                        <td class="py-2 pe-3 text-end">{{ $report['receipts_total'] }}</td>
                        <td class="py-2 pe-3 text-end">{{ $report['payments_total'] }}</td>
                        <td class="py-2 text-end">{{ $report['closing'] }}</td>
                    </tr>
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
