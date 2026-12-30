@extends('layouts.portal')
@php($low = $balance && $balance['credit'] !== null && $balance['credit'] < \App\Services\Onfon::LOW)
@section('title', 'SMS')
@section('sub', 'Send your customers their receipts under your own shop name. You can also leave this off.')
@section('content')
@if ($saved && ! $account)<div class="note"><b>Your keys must be entered again.</b> The saved ones can no longer be opened, so Bingwa Pap handles your receipts as before.</div>
@elseif ($unsent)<p class="err" role="alert"><b>The last receipt was not sent.</b> {{ $unsent }} Your orders are not affected.</p>
@elseif ($balance['problem'] ?? null)<p class="err" role="alert"><b>We could not check your SMS account.</b> {{ $balance['problem'] }}</p>
@elseif ($low)<p class="note"><b>Your SMS credit is running low.</b> Top up your Onfon account so receipts keep going out.</p>@endif
@if ($account)<div class="kpis"><x-kpi label="SMS credit" icon="coin" :value="$balance['credit'] === null ? 'Unknown' : \App\Support\Money::kes((int) round($balance['credit'] * 100))" :note="$balance['credit'] === null ? 'Onfon did not tell us' : ($low ? 'Running low, top up soon' : 'in your Onfon account')"/>
<x-kpi label="Sent today" icon="chat" :value="number_format($today['sent'] ?? 0)" note="accepted by Onfon"/>
<x-kpi label="Failed today" icon="target" :value="number_format($today['failed'] ?? 0)" :note="($today['failed'] ?? 0) ? 'See the reasons below' : 'None'"/>
<x-kpi label="Sender ID" icon="tag" :value="$account['sender']" note="shown on the customer's phone"/></div>
@else<section class="card"><header style="margin:0"><div><h2>Your receipts now</h2><p>{{ ['platform' => 'Bingwa Pap texts each customer a receipt after the bundle is delivered. You pay nothing for it, and you do not need to do anything here.', 'phone' => 'Your selling phone texts each customer a receipt after the bundle is delivered. Your line pays for those messages.', 'none' => 'Customers get no receipt by SMS. Connect an account of your own to send them.'][$receiptsBy] }}</p></div><span class="pill {{ $receiptsBy === 'none' ? 'cancelled' : 'approved' }}">{{ ['platform' => 'Sent for you', 'phone' => 'Sent by your phone', 'none' => 'Off'][$receiptsBy] }}</span></header></section>@endif
<form class="card st" method="post" action="{{ route('agent.sms') }}" autocomplete="off">@csrf<header><div><h2>Your own Onfon Media account</h2><p>We send you one test message with these details. They are saved only if Onfon accepts it.</p></div><span class="pill {{ $account ? 'approved' : 'pending' }}">{{ $account ? 'Connected' : 'Not connected' }}</span></header>
<div class="fields">@include('partials.sms-fields')
<label>Send the test to<input name="test_phone" id="test_phone" type="tel" inputmode="tel" value="{{ old('test_phone', \App\Support\Phone::display($agent->user->phone)) }}" placeholder="07XX XXX XXX" required></label></div>
<p class="s">Onfon Media gives you all of these when you open an SMS account with them. Each receipt then uses your credit and shows your sender ID. Sign-in codes and notices to you still come from Bingwa Pap.</p>
<div class="row"><button class="btn">Test and save</button><span class="s">Costs one SMS. Your keys are stored encrypted and are never shown again after saving.</span></div></form>
@if ($saved)<section class="card st"><h2>Disconnect your account</h2><p class="s">{{ ['platform' => 'Bingwa Pap then sends your receipts again, at no cost to you.', 'phone' => 'Your selling phone then sends your receipts again.', 'none' => 'Your customers then get no more receipts by SMS.'][$receiptsBy] }} Selling goes on as usual.</p><form method="post" action="{{ route('agent.sms') }}">@csrf @method('delete')<button class="btn alt sm" data-confirm="Disconnect your Onfon account and delete its keys?">Disconnect</button></form></section>@endif
@if ($account || $logs->isNotEmpty())<section class="card"><header><div><h2>Latest messages</h2><p>Sent from your own account.</p></div></header>
@if ($logs->isEmpty())<div class="empty"><x-icon name="chat"/><h3>No messages yet</h3><p>Receipts are listed here after your next delivery.</p></div>@else @include('partials.sms-log')@endif</section>@endif
@endsection
