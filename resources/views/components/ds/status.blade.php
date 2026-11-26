@props(['tone' => 'neutral'])
{{-- Restrained status pill: neutral | info | success | warning | danger --}}
<span {{ $attributes->class(['ds-status', "ds-status--{$tone}"]) }}>{{ $slot }}</span>
