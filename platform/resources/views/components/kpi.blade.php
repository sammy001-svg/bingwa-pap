@props(['label', 'icon', 'value', 'change' => false, 'note' => '', 'spark' => []])
@php
$spark = array_values(array_filter($spark, fn ($v) => $v !== null));
$top = $spark ? max($spark) : 0;
$last = count($spark) - 1;
@endphp
<div class="card kpi" data-tilt><div class="t">{{ $label }}<x-icon :name="$icon"/></div><div class="big">{{ $value }}</div>
<small>@if ($change === null) No earlier sales to compare @elseif ($change === 0) No change {{ $note }} @elseif ($change !== false)<span class="{{ $change < 0 ? 'down' : 'up' }}">{{ $change < 0 ? '↓' : '↑' }} {{ abs($change) }}%</span>  {{ $note }} @else {{ $note }} @endif</small>
@if ($last > 1 && $top > 0)<svg class="spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><path d="M{{ collect($spark)->map(fn ($v, $i) => round($i * 100 / $last, 1).' '.round(28 - 26 * $v / $top, 1))->implode('L') }}"/></svg>@endif</div>
