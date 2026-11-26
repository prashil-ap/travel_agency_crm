@php $voucherUrl = fn ($id) => \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $id]); @endphp
<x-filament-panels::page>
    @include('filament.app.pages.books._filters')

    @if ($report)
        <x-filament::section>
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left dark:border-white/10">
                        <th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Type') }}</th>
                        <th class="py-2 pe-3">{{ __('Account / narration') }}</th><th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 pe-3 text-end">{{ __('Credit') }}</th><th class="py-2">{{ __('Posted by') }}</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($report['entries'] as $e)
                    <tr class="border-t border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                        <td class="py-1.5 pe-3 whitespace-nowrap">{{ \Illuminate\Support\Carbon::parse($e['date'])->format('d M Y') }}</td>
                        <td class="py-1.5 pe-3 font-mono"><a class="text-primary-600 hover:underline" href="{{ $voucherUrl($e['id']) }}">{{ $e['number'] }}</a>
                            @if ($e['reversed'])<x-filament::badge color="danger" class="ms-1 inline-flex">Reversed</x-filament::badge>@endif</td>
                        <td class="py-1.5 pe-3">{{ $e['type'] }}</td>
                        <td class="py-1.5 pe-3 font-medium" colspan="3">{{ $e['narration'] }} @if ($e['reference'])<span class="text-gray-500">· {{ $e['reference'] }}</span>@endif</td>
                        <td class="py-1.5 text-gray-500">{{ $e['posted_by'] }}</td>
                    </tr>
                    @foreach ($e['lines'] as $l)
                        <tr>
                            <td colspan="3"></td>
                            <td class="py-1 pe-3 {{ (float) $l['credit'] ? 'ps-6' : '' }}">{{ $l['account'] }} @if ($l['description'])<span class="text-gray-500">· {{ $l['description'] }}</span>@endif</td>
                            <td class="py-1 pe-3 text-end">{{ (float) $l['debit'] ? $l['debit'] : '' }}</td>
                            <td class="py-1 pe-3 text-end">{{ (float) $l['credit'] ? $l['credit'] : '' }}</td>
                            <td></td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="7" class="py-4 text-center text-gray-500">No vouchers in this period.</td></tr>
                @endforelse
                    <tr class="border-t-2 border-gray-300 font-semibold dark:border-white/20">
                        <td colspan="4" class="py-2">Totals</td>
                        <td class="py-2 pe-3 text-end">{{ $report['debit_total'] }}</td>
                        <td class="py-2 pe-3 text-end">{{ $report['credit_total'] }}</td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
