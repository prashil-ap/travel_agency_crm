@props(['title', 'subtitle' => null, 'href' => null, 'linkLabel' => 'View all', 'flush' => false])
{{-- Card with a compact header and optional "view all" link. flush = no inner padding (for tables). --}}
<section {{ $attributes->class(['ds-panel']) }}>
    <header class="ds-panel__head">
        <div>
            <h3 class="ds-panel__title">{{ $title }}</h3>
            @if ($subtitle)<p class="ds-panel__subtitle">{{ $subtitle }}</p>@endif
        </div>
        @if ($href)<a href="{{ $href }}" class="ds-panel__link">{{ __($linkLabel) }} →</a>@endif
    </header>
    <div @class(['ds-panel__body', 'ds-panel__body--flush' => $flush])>
        {{ $slot }}
    </div>
</section>
