@extends('layouts.app')
@section('title', 'Enter your code')
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ $action }}">@csrf
<h2>Check your phone</h2><p>{{ $message }}</p>@include('partials.devcode')@include('partials.messages')
<label>6-digit code<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus></label>
<button class="btn w">Confirm</button><p><a href="{{ $back }}">Start again</a></p></form></div>
@endsection
