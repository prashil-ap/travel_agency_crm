<x-filament-panels::page>
    <form wire:submit="run" class="flex items-end gap-4 print:hidden">
        <div class="grow">{{ $this->form }}</div>
        <x-filament::button type="submit" icon="heroicon-o-arrow-path">Show</x-filament::button>
    </form>

    @php $table = $this->reportTable(); @endphp
    @if (! empty($table['notice']))
        <div class="ds-panel ds-panel--{{ $table['notice']['tone'] }} rounded-lg border px-4 py-3 text-sm {{ $table['notice']['tone'] === 'danger' ? 'border-danger-300 bg-danger-50 text-danger-700' : 'border-success-300 bg-success-50 text-success-700' }}">
            {{ $table['notice']['text'] }}
        </div>
    @endif

    <x-filament::section :heading="__($table['title'])" :description="$table['subtitle'] ?? null">
        <div class="overflow-x-auto">
            <table class="ds-report w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 text-left">
                        @foreach ($table['columns'] as $col)
                            <th class="py-2 pe-3 {{ ($col['numeric'] ?? false) ? 'text-end' : '' }}">{{ __($col['label']) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($table['rows'] as $row)
                        @php $style = $row['style'] ?? null; @endphp
                        <tr @class([
                            'border-b border-gray-100',
                            'bg-gray-50 font-semibold text-primary-700' => $style === 'heading',
                            'font-semibold' => in_array($style, ['subtotal', 'total'], true),
                            'border-t-2 border-gray-400' => $style === 'total',
                        ])>
                            @foreach ($row['cells'] as $i => $cell)
                                @php $numeric = $table['columns'][$i]['numeric'] ?? false; @endphp
                                <td @class(['py-1.5 pe-3', 'text-end ds-num whitespace-nowrap' => $numeric, 'text-danger-600' => $numeric && is_string($cell) && str_starts_with($cell, '-')])>
                                    @if ($i === 0 && ! empty($row['url']))
                                        <a class="text-primary-600 hover:underline" href="{{ $row['url'] }}">{{ $cell }}</a>
                                    @else
                                        {{ $cell }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($table['columns']) }}" class="py-6 text-center text-gray-500">No posted entries for this selection.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
</x-filament-panels::page>
