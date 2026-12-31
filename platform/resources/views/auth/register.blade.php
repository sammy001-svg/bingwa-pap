@extends('layouts.app')
@section('title', 'Create an account')
{{-- Search engines should send people here to open a shop. The customer form has the same address without ?type=agent. --}}
@if ($type === 'agent')@php($seo = ['title' => 'Become an agent: open your bundle shop', 'about' => 'Open your own bundle shop on Bingwa Pap. Add your Till or Paybill, pair your phone, set your prices and start selling data, minutes and SMS.', 'path' => route('register', ['type' => 'agent'], false), 'image' => 'share', 'alt' => 'Bingwa Pap: your Paybill sells bundles while you rest'])@endif
@section('body', 'night')
@section('content')
@php($type = old('type', $type))
<div class="band page"><form class="card st narrow" method="post" action="{{ route('register') }}">@csrf
<h1 class="h2">Create your account</h1>@include('partials.messages')
<label>I want to<select name="type" id="type"><option value="customer" @selected($type === 'customer')>Buy bundles</option><option value="agent" @selected($type === 'agent')>Sell bundles as an agent</option></select></label>
<label>Your name<input name="name" autocomplete="name" value="{{ old('name') }}" maxlength="100" required></label>
<label>Phone number<input name="phone" inputmode="tel" autocomplete="tel" value="{{ \App\Support\Phone::display((string) old('phone')) }}" placeholder="07XX XXX XXX" required></label><p class="s">07, 01, 7 or +254 at the start: all of them work.</p>
<div class="st" id="shop"><label>Shop name (agents)<input name="shop_name" value="{{ old('shop_name') }}" maxlength="100"></label><label>Town (agents)<input name="town" value="{{ old('town') }}" maxlength="100"></label></div>
<label>Password<input name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" data-peek required></label><p class="s">At least 8 characters, with a letter and a number.</p>
<label>Type the password again<input name="password_confirmation" type="password" autocomplete="new-password" data-peek required></label>
<button class="btn w">Send me a code</button><p>Have an account? <a href="{{ route('login') }}">Sign in</a></p></form></div>
@endsection
