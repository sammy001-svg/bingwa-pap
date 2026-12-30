@props(['label', 'value', 'percent'])
<div class="gauge"><div><svg viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="42"/>@if ($percent > 0)<circle class="v" cx="50" cy="50" r="42" pathLength="100" stroke-dasharray="{{ min(100, $percent) }} 200" transform="rotate(-90 50 50)"/>@endif</svg><b>{{ $value }}</b></div><small>{{ $label }}</small></div>
