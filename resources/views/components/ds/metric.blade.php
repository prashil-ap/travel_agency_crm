@props(['label', 'value', 'hint' => null, 'tone' => null, 'href' => null])
{{-- Compact KPI tile. tone: null | success | warning | danger --}}
<{{ $href ? 'a' : 'div' }} @if($href) href="{{ $href }}" @endif {{ $attributes->class(['ds-metric', "ds-metric--{$tone}" => $tone]) }}>
    <span class="ds-metric__label">{{ $label }}</span>
    <span class="ds-metric__value ds-num">{{ $value }}</span>
    @if ($hint)
        <span class="ds-metric__hint">{{ $hint }}</span>
    @endif
</{{ $href ? 'a' : 'div' }}>
