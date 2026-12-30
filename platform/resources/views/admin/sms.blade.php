@extends('layouts.portal')
@section('title', 'SMS')
@section('sub', 'Sign-in codes, notices and receipts all go through your Shanfix SMS account.')
@section('content')
@unless ($ready)<div class="note"><b>Shanfix SMS is not connected yet.</b> Fill in your account details below.</div>@endunless
@if (app()->environment('local'))<div class="note">Practice mode: this computer writes texts to a log and sends nothing, except for the tests below.</div>@endif
<div class="kpis"><x-kpi label="Units left" icon="coin" :value="$balance['units'] === null ? 'Unknown' : number_format($balance['units'])" :note="$balance['problem'] ?? ($balance['units'] < 100 ? 'Running low, top up soon' : 'in your Shanfix account')"/>
<x-kpi label="Sent today" icon="chat" :value="number_format($today['sent'] ?? 0)" note="accepted by Shanfix SMS"/>
<x-kpi label="Failed today" icon="target" :value="number_format($today['failed'] ?? 0)" :note="($today['failed'] ?? 0) ? 'See the reasons below' : 'None'"/>
<x-kpi label="Sender ID" icon="tag" :value="config('services.shanfix.sender') ?: 'Not set'" note="shown on the customer's phone"/></div>
<form class="card st" method="post" action="{{ route('admin.sms.account') }}" autocomplete="off">@csrf<header><div><h2>Your Shanfix SMS account</h2><p>We check the details and send you one test message. They are saved only if Shanfix accepts both, so a mistake cannot stop sign-in codes.</p></div><span class="pill {{ $ready ? 'approved' : 'pending' }}">{{ $ready ? 'Connected' : 'Not connected' }}</span></header>
<div class="fields"><label>Platform<select name="url" id="url">@foreach (\App\Services\SmsSender::PLATFORMS as $url)<option value="{{ $url }}" @selected(old('url', config('services.shanfix.url')) === $url)>{{ Str::after($url, 'https://') }}</option>@endforeach</select></label>
<label>Client ID<input name="client_id" id="client_id" maxlength="200" value="{{ old('client_id', config('services.shanfix.client_id')) }}" required></label>
<label>API key<input name="api_key" id="api_key" type="password" maxlength="200" autocomplete="new-password" placeholder="{{ config('services.shanfix.key') ? 'Saved. Leave empty to keep it' : '' }}" @required(! config('services.shanfix.key'))></label>
<label>Sender ID<input name="sender" id="sender" maxlength="11" value="{{ old('sender', config('services.shanfix.sender')) }}" placeholder="As approved" required></label>
<label>Send the test to<input name="test_phone" id="test_phone" inputmode="tel" value="{{ old('test_phone') }}" placeholder="07XX XXX XXX" required></label></div>
<div class="row"><button class="btn">Test and save</button><span class="s">Uses one SMS unit. The API key is never shown again after saving.</span></div></form>
<div class="half"><form class="card st" method="post" action="{{ route('admin.sms.settings') }}">@csrf<h2>What we send</h2>
<p class="s">Sign-in codes are always sent. Each text uses units from your account.</p>
<label class="chk"><input type="checkbox" name="sms_agent_notices" id="sms_agent_notices" value="1" @checked($notices)>Tell agents about approval, token payments, low tokens and a silent phone</label>
<label>Customer receipts<select name="receipts_by" id="receipts_by"><option value="phone" @selected($receiptsBy === 'phone')>Sent by the agent's phone (the agent pays)</option><option value="shanfix" @selected($receiptsBy === 'shanfix')>Sent by Shanfix SMS (we pay)</option><option value="none" @selected($receiptsBy === 'none')>No receipts</option></select></label><button class="btn">Save</button></form>
<form class="card st" method="post" action="{{ route('admin.sms.test') }}">@csrf<h2>Send a test</h2><p class="s">Sends one real message and uses one unit.</p><label>Phone number<input name="phone" id="phone" inputmode="tel" placeholder="07XX XXX XXX" value="{{ old('phone') }}" required></label><button class="btn" @disabled(! $ready)>Send test message</button></form></div>
<section class="card"><header><div><h2>Message log</h2><p>The words are never kept here, because they can hold sign-in codes.</p></div></header>
@if ($logs->isEmpty())<div class="empty"><x-icon name="chat"/><h3>No messages yet</h3><p>Codes, notices and receipts are listed here.</p></div>@else<div class="wrap"><table class="stack"><thead><tr><th>Type</th><th>Result</th><th>To</th><th class="r">When</th></tr></thead><tbody>
@foreach ($logs as $log)<tr><td><b>{{ \App\Models\SmsLog::KINDS[$log->kind] }}</b>@if ($log->reason)<small>{{ $log->reason }}</small>@elseif ($log->provider_id)<small>Shanfix message {{ $log->provider_id }}</small>@endif</td><td><span class="pill {{ ['sent' => 'delivered', 'failed' => 'failed'][$log->status] ?? 'cancelled' }}">{{ ucfirst($log->status) }}</span></td><td>{{ \App\Support\Phone::masked($log->phone) }}</td><td class="r"><small>{{ $log->created_at->timezone('Africa/Nairobi')->format('j M, H:i') }}</small></td></tr>@endforeach</tbody></table></div>@endif</section>{{ $logs->links('partials.pages') }}
@endsection
