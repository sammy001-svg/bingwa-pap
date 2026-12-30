@props(['series', 'range', 'title' => 'Sales', 'second' => 'Orders', 'unit' => 'delivered', 'sub' => null])
@php($shown = array_filter($series, fn ($d) => $d['cents'] !== null))
<section class="card"><header><div><h2>{{ $title }}</h2><p>{{ $sub ?? ($range === 'today' ? 'Each hour today' : "Each day, last $range days") }}</p></div>
<div class="seg" role="group" aria-label="Show"><button type="button" data-for="sales" data-metric="cents" aria-pressed="true">KES</button><button type="button" data-for="sales" data-metric="orders" aria-pressed="false">{{ $second }}</button></div></header>
@if (array_sum(array_column($shown, 'orders')))
<div class="chart" id="sales" data-unit="{{ $unit }}" data-points="{{ json_encode($series) }}"><svg tabindex="0" role="img" aria-label="{{ $title }} line chart. Use the left and right arrow keys to read each point, or open the table below."></svg><div class="tip" hidden></div></div>
<details class="view"><summary>See as a table</summary><div><table><thead><tr><th>{{ $range === 'today' ? 'Hour' : 'Day' }}</th><th class="r">Sales</th><th class="r">{{ Str::ucfirst($unit) }}</th></tr></thead><tbody>@foreach (array_reverse($shown) as $d)<tr><td>{{ $d['label'] }}</td><td class="r">{{ $d['money'] }}</td><td class="r">{{ $d['orders'] }}</td></tr>@endforeach</tbody></table></div></details>
@else<div class="empty"><x-icon name="money"/><h3>No sales in this period</h3><p>They are drawn here as soon as they come in.</p></div>@endif</section>
