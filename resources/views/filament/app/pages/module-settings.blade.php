<x-filament-panels::page>
    <p class="text-sm text-gray-600 dark:text-gray-400">
        Core modules are always on. Optional modules must be included in your subscription plan.
        Switching a module off hides it for all staff but keeps every existing record.
    </p>

    @php($rows = $this->getRows())

    @foreach (['Core modules' => fn ($r) => $r['core'], 'Optional modules' => fn ($r) => ! $r['core']] as $heading => $filter)
        <x-filament::section :heading="$heading">
            <ul class="divide-y divide-gray-100 dark:divide-white/10" role="list">
                @foreach (array_filter($rows, $filter) as $row)
                    @php($m = $row['module'])
                    <li class="flex flex-wrap items-center justify-between gap-3 py-3" wire:key="module-{{ $m->value }}">
                        <div class="min-w-0">
                            <p class="font-medium text-gray-950 dark:text-white">{{ $m->label() }}</p>
                            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $m->description() }}</p>
                            @if ($m->dependencies())
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    Requires: {{ implode(', ', array_map(fn ($d) => $d->label(), $m->dependencies())) }}
                                </p>
                            @endif
                        </div>

                        <div class="flex items-center gap-2">
                            @if ($row['core'])
                                <x-filament::badge color="gray">Core · always on</x-filament::badge>
                            @elseif (! $row['entitled'])
                                <x-filament::badge color="danger">Not in your plan</x-filament::badge>
                            @elseif ($row['enabled'])
                                <x-filament::badge color="success">Enabled</x-filament::badge>
                                <x-filament::button size="sm" color="gray"
                                    wire:click="disableModule('{{ $m->value }}')"
                                    wire:confirm="Disable {{ $m->label() }}? Staff will lose access. Existing records are kept.">
                                    Disable
                                </x-filament::button>
                            @elseif ($row['switched_on'] && $row['missing_dependencies'])
                                <x-filament::badge color="warning">
                                    Waiting for {{ implode(', ', array_map(fn ($d) => $d->label(), $row['missing_dependencies'])) }}
                                </x-filament::badge>
                            @else
                                <x-filament::badge color="gray">Disabled</x-filament::badge>
                                <x-filament::button size="sm" wire:click="enableModule('{{ $m->value }}')">
                                    Enable
                                </x-filament::button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
