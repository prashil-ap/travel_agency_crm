@props(['icon' => 'heroicon-o-inbox', 'title', 'text' => null])
<div class="ds-empty">
    <x-filament::icon :icon="$icon" class="ds-empty__icon" />
    <p class="ds-empty__title">{{ $title }}</p>
    @if ($text)<p class="ds-empty__text">{{ $text }}</p>@endif
    {{ $slot }}
</div>
