@extends('layouts.app')
@section('title', 'Reset password')
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ route('password.request') }}">@csrf
<h2>Reset your password</h2>@include('partials.messages')
<label>Phone number<input name="phone" inputmode="tel" autocomplete="tel" value="{{ \App\Support\Phone::display((string) old('phone')) }}" required autofocus></label>
<button class="btn w">Send me a code</button><p><a href="{{ route('login') }}">Back to sign in</a></p></form></div>
@endsection
