@extends('layouts.portal')
@php
$support = auth()->user()->role === \App\Enums\Role::Support;
$jobs = array_filter([['New shops to review', $pendingCount, route('admin.agents', ['status' => 'pending'])], $support ? null : ['Token payments to check', $claims, route('admin.tokens')], ['Orders shops must fix', $stuck, route('admin.orders', ['status' => 'attention'])]]);
$todo = array_sum(array_column($jobs, 1));
@endphp
@section('title', 'Overview')
@section('sub', now('Africa/Nairobi')->format('l j F, H:i'))
@section('actions')<x-range :range="$range"/><a class="btn alt" href="{{ request()->fullUrl() }}"><x-icon name="refresh"/>Refresh</a>@endsection
@section('content')
@if (auth()->user()->role === \App\Enums\Role::Admin && \App\Support\CronJob::state() !== 'on')<div class="note"><b>The cron job is not running every minute.</b> Payments and silent phones may wait for a second look. <a href="{{ route('admin.cron') }}">Fix it</a></div>@endif
@if ($lostCodes->isNotEmpty())<div class="note"><b>{{ $lostCodes->count() }} sign-in {{ Str::plural('code', $lostCodes->count()) }} could not be sent in the last 24 hours.</b> The newest was for {{ \App\Support\Phone::masked($lostCodes->first()->phone) }}: {{ $lostCodes->first()->reason }} <a href="{{ route('admin.sms') }}">See the message log</a></div>@endif
<section class="card stage"><div><h2>{{ $todo ? number_format($todo).' '.Str::plural('thing', $todo).' '.($todo === 1 ? 'needs' : 'need').' attention' : 'All clear. Nothing is waiting.' }}</h2><p>{{ $phones ? "$online of $phones selling ".Str::plural('phone', $phones).' online now.' : 'No selling phone is paired yet.' }}</p>
<div class="keys">@foreach ($jobs as [$what, $n, $url])<a class="key {{ $n ? 'lit' : '' }}" href="{{ $url }}"><b>{{ number_format($n) }}</b>{{ $what }}</a>@endforeach</div></div>
<div class="scene" aria-hidden="true"><div class="rig"><div class="slab"><i></i><i></i><i></i><i></i></div><span class="chip c1">1.25GB</span><span class="chip c2">45 min</span><span class="chip c3">200 SMS</span></div></div></section>
<div class="kpis"><x-kpi label="Bundles delivered" icon="orders" :spark="array_column($series, 'orders')" :value="number_format($summary['orders'])" :change="$summary['change']['orders']" :note="$summary['versus']"/>
<x-kpi label="Paid to shops" icon="money" :spark="array_column($series, 'cents')" :value="\App\Support\Money::kes($summary['cents'])" :change="$summary['change']['cents']" :note="$summary['versus']"/>
<x-kpi label="Shops selling" icon="shop" :value="number_format($summary['shops'])" :change="$summary['change']['shops']" :note="$summary['versus']"/>
@if ($support)<x-kpi label="Success rate" icon="target" :value="$summary['success'] === null ? 'None yet' : $summary['success'].'%'" note="of finished orders"/>@else<x-kpi label="Our token income" icon="coin" :value="\App\Support\Money::kes($income)" :note="'in '.now('Africa/Nairobi')->format('F')"/>@endif</div>
<div class="cols"><div><x-chart :series="$series" :range="$range" title="Sales through all shops"/>
@if ($pendingCount)<section class="card"><header><div><h2>New shops to review</h2><p>Oldest first</p></div><a href="{{ route('admin.agents', ['status' => 'pending']) }}">See all {{ $pendingCount }}</a></header><ul class="list">@foreach ($pending as $agent)<li><span class="av">{{ Str::upper(Str::substr($agent->shop_name, 0, 1)) }}</span><span class="g"><a href="{{ route('admin.agent', $agent) }}">{{ $agent->shop_name }}</a><small>{{ $agent->user->name }}, {{ $agent->town }}. Asked {{ $agent->created_at->diffForHumans() }}</small></span>@include('admin.actions')</li>@endforeach</ul></section>@endif
<section class="card"><header><h2>Latest orders</h2><a href="{{ route('admin.orders') }}">See all orders</a></header>@if ($recent->isEmpty())<div class="empty"><x-icon name="orders"/><h3>No orders yet</h3><p>Orders from every shop appear here.</p></div>@else @include('partials.orders', ['orders' => $recent, 'brief' => true])@endif</section></div>
<div><section class="card"><header><h2>Health</h2></header><div class="gauges" style="margin:0"><x-gauge label="Orders that succeeded" :value="$summary['success'] === null ? 'None' : $summary['success'].'%'" :percent="$summary['success'] ?? 0"/><x-gauge label="Phones online" :value="$online.' of '.$phones" :percent="$phones ? round(100 * $online / $phones) : 0"/></div></section>
<section class="card"><header><div><h2>Top shops</h2><p>Orders delivered</p></div></header>@if ($shops->isEmpty())<p class="s">No deliveries in this period.</p>@else<ol class="rank">@foreach ($shops as $s)<li><div><a href="{{ route('admin.agent', $s->id) }}">{{ $s->shop_name }}</a><b>{{ number_format($s->orders) }}</b></div><i style="width:{{ round(100 * $s->orders / $shops->max('orders')) }}%"></i></li>@endforeach</ol>@endif</section></div></div>
@endsection
