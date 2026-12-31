@extends('layouts.app')
@php($seo = ['title' => 'Agent login', 'about' => 'Sign in to your Bingwa Pap shop to see orders, set bundle prices, make your poster, pair selling phones and buy tokens.', 'path' => route('login', absolute: false), 'image' => 'share', 'alt' => 'Bingwa Pap'])
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ route('login') }}">@csrf
<h1 class="h2">Sign in</h1>@include('partials.messages')
<label>Phone number<input name="phone" inputmode="tel" autocomplete="username" value="{{ old('phone') }}" required autofocus></label>
<label>Password<input name="password" type="password" autocomplete="current-password" data-peek required></label>
<button class="btn w">Sign in</button>
<p><a href="{{ route('password.request') }}">Forgot your password?</a></p><p>New here? <a href="{{ route('register') }}">Create an account</a></p></form>
@if ($help = \App\Support\Contact::whatsapp('Hi, I need help signing in to Bingwa Pap'))<p class="narrow help">Need help setting up? <a href="{{ $help }}" target="_blank" rel="noopener">Ask us on WhatsApp</a></p>@endif</div>
@endsection
