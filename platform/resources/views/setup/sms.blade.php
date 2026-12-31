@extends('setup.layout')
@section('title', 'SMS')
@section('content')
<h1>Connect your SMS account</h1>
<p class="lead">It sends every sign-in code, so nobody can sign in without it. We check the account by texting a code to {{ \App\Support\Phone::display($admin['phone']) }}.</p>
@include('partials.messages')
<form class="st" method="post" action="{{ route('setup.sms') }}" autocomplete="off" data-busy="Sending the code…">@csrf
<div class="fields two">@include('partials.sms-fields')</div>
<p class="s">Your SMS company gives you all of these for your account. The check costs one SMS.</p>
<button class="btn go">Send me the code</button></form>
@endsection
