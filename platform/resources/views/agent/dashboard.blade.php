@extends('layouts.portal')
@php($approved = $agent->status === \App\Enums\AgentStatus::Approved)
@php($pace = $range === 'today' ? 0 : $summary['orders'] * $agent->orderCost() / (int) $range)
@section('title', 'Dashboard')
@section('heading', $agent->shop_name)
@section('sub', now('Africa/Nairobi')->format('l j F, H:i'))
@section('actions')<x-range :range="$range"/><a class="btn alt" href="{{ request()->fullUrl() }}"><x-icon name="refresh"/>Refresh</a>@endsection
@section('content')
@unless ($approved)<div class="note"><b>{{ ['pending' => 'We are reviewing your shop', 'rejected' => 'Your shop was not approved', 'suspended' => 'Your shop is suspended'][$agent->status->value] }}.</b> {{ $agent->status === \App\Enums\AgentStatus::Pending ? 'You can set everything up now. We text you as soon as our team approves it, and then you can start selling.' : 'You cannot sell at the moment. Contact support for help.' }}</div>@endunless
@if ($approved && $agent->lowOnTokens())<p class="note">{{ ! $agent->hasTokens() ? 'You do not have enough tokens, so orders are waiting.' : 'Only '.$agent->tokens.' '.Str::plural('token', $agent->tokens).' left. Each delivered order uses '.$agent->orderCost().'.' }} <a href="{{ route('agent.tokens') }}">Buy tokens</a></p>@elseif ($approved && $agent->planEndsSoon())<p class="note"><b>Your unlimited plan ends at {{ $agent->unlimited_until->timezone('Africa/Nairobi')->format('H:i') }}.</b> {{ $agent->tokens >= $agent->orderCost() ? 'Orders then use your '.number_format($agent->tokens).' tokens.' : 'New orders then wait.' }} <a href="{{ route('agent.tokens') }}">Buy more days</a></p>@endif
@if ($agent->canSell() && $devices->isNotEmpty() && $devices->every(fn ($d) => $d->advice() !== null))<p class="note"><b>Your shop is on, but no phone is sending bundles.</b> {{ $devices->first()->name }}: {{ $devices->first()->advice() }} Customers can still pay, and their orders wait.</p>@endif
@if ($unsent)<p class="note"><b>The last receipt to a customer was not sent.</b> {{ $unsent }} <a href="{{ route('agent.sms') }}">Open SMS</a></p>@endif
@if ($left)<section class="card"><header><div><h2>Get ready to sell</h2><p>{{ 3 - count($left) }} of 3 steps done</p></div></header><ul class="list">
@foreach ([['Add your Paybill or Till number', 'Add number', 'agent.settings'], ['Set a price for at least one bundle', 'Set prices', 'agent.offers'], ['Pair your selling phone', 'Pair phone', 'agent.phones']] as [$step, $go, $to])@php($todo = in_array($step, $left))
<li><span class="tick {{ $todo ? '' : 'on' }}">@unless ($todo)<x-icon name="check"/>@endunless</span><span class="g">{{ $step }}</span>@if ($todo)<a class="btn sm" href="{{ route($to) }}">{{ $go }}</a>@else<small>Done</small>@endif</li>@endforeach</ul></section>@endif
<div class="kpis"><x-kpi label="Sales" icon="money" :spark="array_column($series, 'cents')" :value="\App\Support\Money::kes($summary['cents'])" :change="$summary['change']['cents']" :note="$summary['versus']"/>
<x-kpi label="Delivered" icon="orders" :spark="array_column($series, 'orders')" :value="number_format($summary['orders'])" :change="$summary['change']['orders']" :note="$summary['versus']"/>
<x-kpi label="Customers" icon="users" :value="number_format($summary['customers'])" :change="$summary['change']['customers']" :note="$summary['versus']"/>
<x-kpi label="Success rate" icon="target" :value="$summary['success'] === null ? 'None yet' : $summary['success'].'%'" note="of finished orders"/></div>
<div class="cols"><div><x-chart :series="$series" :range="$range"/>
<section class="card"><header><h2>Latest orders</h2><a href="{{ route('agent.orders') }}">See all orders</a></header>
@if ($recent->isEmpty())<div class="empty"><x-icon name="orders"/><h3>No orders yet</h3><p>They appear here as soon as a customer pays.</p></div>@else @include('partials.orders', ['orders' => $recent, 'brief' => true])@endif</section></div>
<div><section class="card"><header><h2>Needs you</h2>@if ($attentionCount)<a href="{{ route('agent.orders', ['status' => 'attention']) }}">{{ $attentionCount > 4 ? "See all $attentionCount" : 'Open' }}</a>@endif</header>
@if ($attentionCount)<ul class="list">@foreach ($attention as $order)<li><span class="g"><b>{{ $order->bundle?->title() ?? 'No matching offer' }}</b><small>{{ $order->payment->receipt }}, {{ \App\Support\Money::kes($order->payment->amount_cents) }}</small></span><span class="pill {{ $order->status->value }}">{{ $order->status->label() }}</span></li>@endforeach</ul>
@else<ul class="list"><li><span class="tick on"><x-icon name="check"/></span><span class="g">Nothing to fix.</span></li></ul>@endif
@if ($waiting)<p class="s" style="margin-top:12px">{{ $waiting }} {{ Str::plural('order', $waiting) }} waiting for your phone.</p>@endif</section>
<section class="card"><header><h2>Selling phone</h2><a href="{{ route('agent.phones') }}">Manage</a></header><ul class="list">
@forelse ($devices as $device)<li><span class="g"><b>{{ $device->name }}</b><small>{{ $device->last_seen_at ? 'Seen '.$device->last_seen_at->diffForHumans() : 'Not seen yet' }}</small></span><x-phone-state :device="$device"/></li>@empty<li>No phone paired yet.</li>@endforelse
@if ($agent->onPlan())<li><span class="g"><b>Unlimited orders</b><small>Until {{ $agent->planEnds() }}</small></span><a href="{{ route('agent.tokens') }}">Buy</a></li></ul></section>
@else<li><span class="g"><b>{{ number_format($agent->tokens) }} tokens</b><small>{{ $pace > 0 ? 'About '.max(1, (int) round($agent->tokens / $pace)).' '.Str::plural('day', max(1, (int) round($agent->tokens / $pace))).' at your current pace' : $agent->orderCost().' used for each delivered order' }}</small></span><a href="{{ route('agent.tokens') }}">Buy</a></li></ul></section>@endif
<section class="card"><header><div><h2>Best sellers</h2><p>Orders delivered</p></div></header>@if ($best->isEmpty())<p class="s">Your most popular bundles show here after your first sales.</p>@else<ol class="rank">@foreach ($best as $b)<li><div><span>{{ \App\Models\Bundle::describe(\App\Enums\BundleKind::from($b->kind), $b->name, $b->validity) }}</span><b>{{ number_format($b->orders) }}</b></div><i style="width:{{ round(100 * $b->orders / $best->max('orders')) }}%"></i></li>@endforeach</ol>@endif</section></div></div>
@endsection
