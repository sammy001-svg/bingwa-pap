@extends('layouts.app')
@section('title', 'Choose a new password')
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ route('password.update') }}">@csrf
<h2>Choose a new password</h2><p>If {{ \App\Support\Phone::masked($phone) }} has an account, a code is on its way.</p>@include('partials.devcode')@include('partials.messages')
<label>6-digit code<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus></label>
<label>New password<input name="password" type="password" autocomplete="new-password" minlength="8" maxlength="72" data-peek required></label>
<label>Type it again<input name="password_confirmation" type="password" autocomplete="new-password" data-peek required></label>
<button class="btn w">Save password</button></form></div>
@endsection
