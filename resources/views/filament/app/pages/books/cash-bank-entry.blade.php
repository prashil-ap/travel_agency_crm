<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Use <b>Receipt</b> and <b>Payment</b> for cash/bank movements that are not customer invoice receipts
        (those are recorded under Billing → Receipts). Use <b>Transfer / deposit</b> to move money between cash and bank accounts.
    </p>

    <x-filament::section :heading="__('Recent cash & bank vouchers')">
        <table class="w-full text-sm">
            <thead><tr class="border-b border-gray-200 text-left dark:border-white/10">
                <th class="py-2 pe-3">{{ __('Date') }}</th><th class="py-2 pe-3">{{ __('Voucher') }}</th><th class="py-2 pe-3">{{ __('Type') }}</th><th class="py-2 pe-3">{{ __('Narration') }}</th><th class="py-2 text-end">{{ __('Amount') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($this->recent() as $e)
                <tr class="border-b border-gray-100 dark:border-white/5">
                    <td class="py-1.5 pe-3">{{ $e->entry_date->format('d M Y') }}</td>
                    <td class="py-1.5 pe-3 font-mono"><a class="text-primary-600 hover:underline" href="{{ \App\Filament\App\Resources\JournalEntries\JournalEntryResource::getUrl('view', ['record' => $e]) }}">{{ $e->number }}</a></td>
                    <td class="py-1.5 pe-3">{{ $e->voucher_type->label() }}</td>
                    <td class="py-1.5 pe-3">{{ $e->narration }}</td>
                    <td class="py-1.5 text-end">{{ $e->total }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-4 text-center text-gray-500">No cash or bank vouchers yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
