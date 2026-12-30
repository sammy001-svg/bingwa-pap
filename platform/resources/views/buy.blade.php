@extends('layouts.app')
@php
use App\Support\{Money, Phone};
$to = Phone::display($checkout->recipient);
$again = route('shop', [$agent->id, Str::slug($agent->shop_name) ?: 'shop', 'bundle' => $checkout->bundle_id]);
$at = ['waiting' => 0, 'paid' => 1, 'sending' => 1, 'help' => 1, 'delivered' => 2][$stage] ?? null;
$steps = ['Payment' => $at ? 'Received' : 'Waiting for your PIN', 'Bundle' => $at === 2 ? 'Delivered' : ($stage === 'help' ? 'With the shop' : ($at ? 'Sending' : 'Next'))];
@endphp
@section('title', 'Your bundle')
@section('content')
<div class="band page"><div class="in narrow st follow" data-stage="{{ $stage }}" data-follow="{{ route('buy.stage', $checkout->token) }}">
<section class="card st" role="status">
@switch($stage)
@case('waiting')<span class="spin" aria-hidden="true"></span><h1>Look at your phone</h1><p>Enter your M-Pesa PIN on <b>{{ Phone::display($checkout->payer) }}</b> to pay <b>{{ Money::kes($checkout->amount_cents) }}</b> to {{ $agent->shop_name }}.</p><p class="s" data-slow hidden>This is taking longer than usual. If you have paid, your bundle will still be sent. Do not pay twice.</p>@break
@case('paid')@case('sending')<span class="spin" aria-hidden="true"></span><h1>Paid. Sending your bundle</h1><p>{{ $checkout->bundle->title() }} is on its way to <b>{{ $to }}</b>. This usually takes less than a minute.</p><p class="s" data-slow hidden>This is taking longer than usual, but your payment is safe with {{ $agent->shop_name }}. You can close this page.</p>@break
@case('delivered')<span class="mark" aria-hidden="true"><x-icon name="check"/></span><h1>Delivered</h1><p>{{ $checkout->bundle->title() }} has been sent to <b>{{ $to }}</b>. Thank you for buying from {{ $agent->shop_name }}.</p>@break
@case('refunded')<h1>Your money was returned</h1><p>{{ $agent->shop_name }} could not send this bundle and says it has returned your {{ Money::kes($checkout->amount_cents) }}.</p>@break
@case('help')<h1>The shop is checking your order</h1><p>We have your payment, but the bundle needs a person to look at it. {{ $agent->shop_name }} has been told. Do not pay again.</p>@break
@default<h1>Not paid</h1><p>{{ $checkout->reason }}</p>
@endswitch
@if ($at !== null)<ol class="t">@foreach ($steps as $name => $word)<li class="{{ $loop->index < $at ? 'd' : '' }}"><span>{{ $name }}</span><span>{{ $word }}</span></li>@endforeach</ol>@endif
</section>
<section class="card"><dl class="facts"><dt>Bundle</dt><dd>{{ $checkout->bundle->title() }}</dd><dt>For</dt><dd>{{ $to }}</dd><dt>Price</dt><dd>{{ Money::kes($checkout->amount_cents) }}</dd>@if ($code = $checkout->order?->payment->code() ?? $checkout->receipt)<dt>M-Pesa code</dt><dd>{{ $code }}</dd>@endif</dl></section>
<div class="row">@if ($stage === 'unpaid')<a class="btn" href="{{ $again }}">Try again</a>@elseif (in_array($stage, ['delivered', 'refunded']))<a class="btn" href="{{ $again }}">Buy another</a>@else<a class="btn alt" href="{{ route('buy', $checkout->token) }}">Check again</a>@endif
@if ($agent->contact_phone)<a class="btn alt" href="tel:+{{ $agent->contact_phone }}">Call the shop</a>@endif</div>
@if (app()->environment('local') && $stage === 'waiting')<p class="s">This computer only: the payment is acted out and finishes in a few seconds. No real money moves.</p>@endif
</div></div>
@endsection
