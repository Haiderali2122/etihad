@props(['icon', 'label', 'tone' => '', 'foot' => null, 'href' => null, 'can' => null])
{{-- With an href the whole card opens the records its figure is made of (for people with the `can` permission). --}}
@php $href = $href && (! $can || auth()->user()?->can($can)) ? $href : null; @endphp
@if ($href)
<a href="{{ $href }}" {{ $attributes->class(['card kpi kpi-link']) }} title="{{ __('See the records') }}">
@else
<div {{ $attributes->class(['card kpi']) }}>
@endif
    <div class="kpi-top"><span class="kpi-label">{{ $label }}</span><span class="kpi-ic {{ $tone }}"><x-icon :name="$icon" /></span></div>
    <div class="kpi-val num">{{ $slot }}</div>
    @if ($foot)
        <div class="kpi-foot"><span>{{ $foot }}</span></div>
    @endif
@if ($href)
</a>
@else
</div>
@endif
