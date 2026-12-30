@props(['range'])
<div class="seg" role="group" aria-label="Period">@foreach (\App\Services\SalesStats::RANGES as $key => $label)<a href="{{ request()->url() }}?range={{ $key }}" @if((string) $key === $range) aria-current="true" @endif>{{ $label }}</a>@endforeach</div>
