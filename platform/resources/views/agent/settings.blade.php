@extends('layouts.portal')
@php($approved = $agent->status === \App\Enums\AgentStatus::Approved)
@section('title', 'Shop settings')
@section('sub', $agent->shop_name.', '.$agent->town)
@section('content')
<div class="half"><form class="card st" method="post" action="{{ route('agent.settings') }}">@csrf<h2>Where customers pay</h2><p class="s">Customers pay you directly. This number is printed on your poster.</p>
<label>Type<select name="pay_type" id="pay_type"><option value="paybill" @selected(old('pay_type', $agent->pay_type) === 'paybill')>Paybill</option><option value="till" @selected(old('pay_type', $agent->pay_type) === 'till')>Till</option></select></label>
<label>Number<input name="pay_number" id="pay_number" inputmode="numeric" value="{{ old('pay_number', $agent->pay_number) }}" required></label><button class="btn">Save</button></form>
<section class="card st"><h2>Your M-Pesa connection</h2><p class="s">Connect your own Daraja app, so customers can buy on your page with an M-Pesa prompt. The money goes straight to you.</p><div class="row"><a class="btn" href="{{ route('agent.mpesa') }}"><x-icon name="card"/>Open M-Pesa</a></div></section>
<section class="card st"><h2>Your poster</h2><p class="s">A picture with your shop name, prices, payment number and contact. It fills itself in.</p><div class="row"><a class="btn" href="{{ route('agent.poster') }}"><x-icon name="image"/>Open my poster</a></div></section>
@if (app()->environment('local', 'testing') && $approved)<section class="card st"><h2>Practice sale</h2><p class="s">This computer only. Acts out a payment. Choose "Use my real phone" to let the practice app answer it.</p><form class="inline" method="post" action="{{ route('agent.practice') }}">@csrf<label>KES<input name="amount" id="amount" value="20" inputmode="numeric" style="width:90px"></label><label>Customer number<input name="recipient" id="recipient" inputmode="tel" value="{{ old('recipient', '0700555121') }}" style="width:150px"></label><label>Phone says<select name="result" id="result"><option value="phone">Use my real phone</option><option value="delivered" selected>Delivered</option><option value="busy">Network busy</option><option value="failed">Failed</option><option value="unknown">Not sure</option></select></label><button class="btn sm">Run</button></form></section>@endif</div>
@endsection
