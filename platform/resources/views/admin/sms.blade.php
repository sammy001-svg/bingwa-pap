@extends('layouts.portal')
@php($low = $balance['credit'] !== null && $balance['credit'] < \App\Services\Onfon::LOW)
@section('title', 'SMS')
@section('sub', 'Sign-in codes, notices and receipts all go through your SMS account.')
@section('content')
@if (! $ready)<div class="note"><b>SMS is not connected yet.</b> Fill in your account details below. On a live site nobody can sign in without it.</div>
@elseif ($balance['problem'])<p class="err" role="alert"><b>We could not check your SMS account.</b> {{ $balance['problem'] }}</p>
@elseif ($low)<p class="note"><b>Your SMS credit is running low.</b> When it is used up, no sign-in codes arrive and nobody can sign in. Top up your SMS account.</p>@endif
@if ($used >= 80)<p class="note"><b>{{ $used >= 100 ? 'Your daily SMS limit is reached.' : "$used% of your daily SMS limit is used." }}</b> {{ $used >= 100 ? 'Some texts are not sent until tomorrow.' : 'At the limit, texts stop until tomorrow.' }} If your sales are really this high, raise the limit under What we send.</p>@endif
@if (app()->environment('local'))<div class="note">Practice mode: this computer writes texts to a log and sends nothing, except for the tests below.</div>@endif
<div class="kpis"><x-kpi label="SMS credit" icon="coin" :value="$balance['credit'] === null ? 'Unknown' : \App\Support\Money::kes((int) round($balance['credit'] * 100))" :note="! $ready ? 'Not connected yet' : ($balance['credit'] === null ? 'We could not read it' : ($low ? 'Running low, top up soon' : 'in your SMS account'))"/>
<x-kpi label="Sent today" icon="chat" :value="number_format($today['sent'] ?? 0)" :note="$used.'% of your daily limit'"/>
<x-kpi label="Failed today" icon="target" :value="number_format($today['failed'] ?? 0)" :note="($today['failed'] ?? 0) ? 'See the reasons below' : 'None'"/>
<x-kpi label="Sender ID" icon="tag" :value="$account['sender'] ?: 'Not set'" note="shown on the customer's phone"/></div>
<form class="card st" method="post" action="{{ route('admin.sms.account') }}" autocomplete="off">@csrf<header><div><h2>Your SMS account</h2><p>We send you one test message with these details. They are saved only if it is accepted, so a mistake cannot stop sign-in codes.</p></div><span class="pill {{ $ready ? 'approved' : 'pending' }}">{{ $ready ? 'Connected' : 'Not connected' }}</span></header>
<div class="fields">@include('partials.sms-fields')
<label>Send the test to<input name="test_phone" id="test_phone" type="tel" inputmode="tel" value="{{ old('test_phone') }}" placeholder="07XX XXX XXX" required></label></div>
<p class="s">Your SMS company gives you all of these. Ask them which sender ID is approved for Safaricom, Airtel and Telkom numbers.</p>
<div class="row"><button class="btn">Test and save</button><span class="s">Costs one SMS. The keys are never shown again after saving.</span></div></form>
<div class="half"><form class="card st" method="post" action="{{ route('admin.sms.settings') }}">@csrf<h2>What we send</h2>
<p class="s">Sign-in codes are always sent. Each text uses credit from your account.</p>
<label class="chk"><input type="checkbox" name="sms_agent_notices" id="sms_agent_notices" value="1" @checked($notices)>Tell agents about approval, token payments, low tokens, the end of a plan and a silent phone</label>
<label>Customer receipts<select name="receipts_by" id="receipts_by"><option value="platform" @selected($receiptsBy === 'platform')>Sent from this account (we pay)</option><option value="phone" @selected($receiptsBy === 'phone')>Sent by the agent's phone (the agent pays)</option><option value="none" @selected($receiptsBy === 'none')>No receipts</option></select></label>
<label>Most texts in a day<input name="sms_daily_limit" id="sms_daily_limit" type="number" inputmode="numeric" min="100" max="1000000" value="{{ old('sms_daily_limit', $limit) }}" required></label>
<p class="s">Protects your credit if somebody misuses the site. Sign-in codes may use this many, and all other texts the same again. We warn you at 80%.</p>
<p class="s">{{ $shops ? $shops.' '.Str::plural('shop', $shops).' connected an SMS account of '.($shops === 1 ? 'its' : 'their').' own. '.($shops === 1 ? 'It sends and pays for its' : 'They send and pay for their').' receipts, whatever you choose here.' : 'A shop can also connect an SMS account of its own. Then it sends and pays for its receipts, whatever you choose here.' }}</p><button class="btn">Save</button></form>
<form class="card st" method="post" action="{{ route('admin.sms.test') }}">@csrf<h2>Send a test</h2><p class="s">Sends one real message and costs one SMS.</p><label>Phone number<input name="phone" id="phone" type="tel" inputmode="tel" placeholder="07XX XXX XXX" value="{{ old('phone') }}" required></label><button class="btn" @disabled(! $ready)>Send test message</button></form></div>
<section class="card"><header><div><h2>Message log</h2><p>The words are never kept here, because they can hold sign-in codes.</p></div></header>
@if ($logs->isEmpty())<div class="empty"><x-icon name="chat"/><h3>No messages yet</h3><p>Codes, notices and receipts are listed here.</p></div>@else @include('partials.sms-log')@endif</section>{{ $logs->links('partials.pages') }}
@endsection
