@extends('layouts.app')
@section('title', 'Sign in')
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ route('login') }}">@csrf
<h2>Sign in</h2>@include('partials.messages')
<label>Phone number<input name="phone" inputmode="tel" autocomplete="username" value="{{ old('phone') }}" required autofocus></label>
<label>Password<input name="password" type="password" autocomplete="current-password" required></label>
<button class="btn w">Sign in</button>
<p><a href="{{ route('password.request') }}">Forgot your password?</a></p><p>New here? <a href="{{ route('register') }}">Create an account</a></p></form>
@if ($help = \App\Support\Contact::whatsapp('Hi, I need help signing in to Bingwa Pap'))<p class="narrow help">Need help setting up? <a href="{{ $help }}" target="_blank" rel="noopener">Ask us on WhatsApp</a></p>@endif</div>
@endsection
