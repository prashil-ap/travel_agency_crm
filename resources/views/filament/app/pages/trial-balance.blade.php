<x-filament-panels::page>
    <form wire:submit="run" class="flex items-end gap-4">
        <div class="grow">{{ $this->form }}</div>
        <x-filament::button type="submit">Refresh</x-filament::button>
    </form>

    @if ($report)
        <x-filament::section>
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left dark:border-white/10">
                        <th class="py-2 pe-3">{{ __('Code') }}</th><th class="py-2 pe-3">{{ __('Account') }}</th><th class="py-2 pe-3">{{ __('Type') }}</th>
                        <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 text-end">{{ __('Credit') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($report['rows'] as $row)
                        <tr class="border-b border-gray-100 dark:border-white/5">
                            <td class="py-1.5 pe-3 font-mono">{{ $row['code'] }}</td>
                            <td class="py-1.5 pe-3">
                                <a class="text-primary-600 hover:underline" href="{{ \App\Filament\App\Pages\AccountLedgerPage::getUrl(['account' => $row['id']]) }}">{{ $row['name'] }}</a>
                            </td>
                            <td class="py-1.5 pe-3 text-gray-500">{{ $row['type'] }}</td>
                            <td class="py-1.5 pe-3 text-end">{{ (float) $row['debit'] ? $row['debit'] : '' }}</td>
                            <td class="py-1.5 text-end">{{ (float) $row['credit'] ? $row['credit'] : '' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-4 text-center text-gray-500">No postings yet.</td></tr>
                    @endforelse
                    <tr class="font-semibold">
                        <td colspan="3" class="py-2">Totals
                            @if ($report['debit_total'] === $report['credit_total'])
                                <x-filament::badge color="success" class="ms-2 inline-flex">Balanced</x-filament::badge>
                            @else
                                <x-filament::badge color="danger" class="ms-2 inline-flex">Out of balance</x-filament::badge>
                            @endif
                        </td>
                        <td class="py-2 pe-3 text-end">{{ $report['debit_total'] }}</td>
                        <td class="py-2 text-end">{{ $report['credit_total'] }}</td>
                    </tr>
                </tbody>
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
