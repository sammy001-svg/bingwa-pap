@extends('setup.layout')
@section('title', 'Your sign-in')
@section('content')
<h1>Your admin sign-in</h1>
<p class="lead">This account controls the whole site. To sign in you type the password, then a code that we text to your phone.</p>
@include('partials.messages')
<form class="st" method="post" action="{{ route('setup.admin') }}">@csrf
<div class="fields two"><label>Your name<input name="name" maxlength="80" autocomplete="name" value="{{ old('name', $admin['name'] ?? '') }}" required autofocus></label>
<label>Your phone number<input name="phone" inputmode="tel" maxlength="40" autocomplete="tel" value="{{ old('phone', isset($admin['phone']) ? \App\Support\Phone::display($admin['phone']) : '') }}" placeholder="07XX XXX XXX" required></label>
<label>Password<input name="password" type="password" minlength="12" maxlength="72" autocomplete="new-password" data-peek required></label>
<label>Type it again<input name="password_confirmation" type="password" minlength="12" maxlength="72" autocomplete="new-password" required></label></div>
<p class="s">At least 12 characters. Three or four words that do not belong together are strong and easy to remember. Use a phone that you always have with you.</p>
<button class="btn go">Continue</button></form>
@endsection
