@extends('setup.layout')
@section('title', 'Shanfix SMS')
@section('content')
<h1>Connect Shanfix SMS</h1>
<p class="lead">It sends every sign-in code, so nobody can sign in without it. We check the account by texting a code to {{ \App\Support\Phone::display($admin['phone']) }}.</p>
@include('partials.messages')
<form class="st" method="post" action="{{ route('setup.sms') }}" autocomplete="off" data-busy="Asking Shanfix…">@csrf
<div class="fields two"><label>Platform<select name="url">@foreach (\App\Services\SmsSender::PLATFORMS as $url)<option value="{{ $url }}" @selected(old('url', $account['url'] ?? null) === $url)>{{ Str::after($url, 'https://') }}</option>@endforeach</select></label>
<label>Sender ID<input name="sender" maxlength="11" value="{{ old('sender', $account['sender'] ?? '') }}" placeholder="As approved" spellcheck="false" required></label>
<label>Client ID<input name="client_id" maxlength="200" value="{{ old('client_id', $account['client_id'] ?? '') }}" spellcheck="false" autocapitalize="none" required></label>
<label>API key<input name="api_key" type="password" maxlength="200" autocomplete="new-password" placeholder="{{ $account ? 'Saved. Leave empty to keep it' : '' }}" data-peek @required(! $account)></label></div>
<p class="s">You find all of them in your Shanfix SMS account. Choose the platform where you sign in to that account. The check uses one SMS unit.</p>
<button class="btn go">Send me the code</button></form>
@endsection
