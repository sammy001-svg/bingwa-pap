@extends('layouts.portal')
@section('title', 'Customers')
@section('sub', 'People who bought from your shop, best customers first.')
@section('content')
<section class="card"><form class="inline" method="get" role="search" style="margin-bottom:36px"><label style="flex:1 1 240px">Search<input type="search" name="q" maxlength="60" value="{{ $search }}" placeholder="Name or phone" style="width:100%;max-width:none"></label><button class="btn">Search</button>@if ($search !== '')<a class="btn alt" href="{{ route('agent.customers') }}">Clear</a>@endif</form>
@if ($customers->isEmpty())<div class="empty"><x-icon name="users"/><h3>No customers found</h3><p>{{ $search !== '' ? 'Try another name or number.' : 'They appear here after their first delivered order.' }}</p></div>
@else<div class="wrap"><table class="stack"><thead><tr><th>Customer</th><th class="r">Spent</th><th class="r">Orders</th><th class="r">Last bought</th><th></th></tr></thead><tbody>@foreach ($customers as $c)@php($phone = \App\Support\Phone::display($c->payer_phone))
<tr><td><b>{{ Str::title(Str::lower($c->name ?: 'Unknown')) }}</b><small>{{ $phone }}</small></td><td class="r"><b>{{ \App\Support\Money::kes($c->cents) }}</b></td><td class="r">{{ number_format($c->orders) }}<span class="s"> {{ Str::plural('order', $c->orders) }}</span></td><td class="r">{{ \Illuminate\Support\Carbon::parse($c->last_at, 'UTC')->timezone('Africa/Nairobi')->format('j M, H:i') }}</td><td class="r full"><a href="{{ route('agent.orders', ['q' => preg_replace('/\D/', '', $phone)]) }}">See orders</a></td></tr>@endforeach</tbody></table></div>@endif</section>{{ $customers->links('partials.pages') }}
@endsection
