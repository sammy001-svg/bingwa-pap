{{-- needs: $route, $test, $reachable, $to (whose account gets the shilling) --}}
@if (($test['state'] ?? null) === 'waiting')<section class="card st wait" data-watch="{{ route($route) }}"><span class="ring" aria-hidden="true"></span><h2>Look at your phone</h2><p role="status">Enter your M-Pesa PIN on <b>{{ \App\Support\Phone::display($test['phone']) }}</b> to pay KES 1.</p><p class="s" data-slow hidden>M-Pesa has not told us the result yet. This page keeps asking for three minutes.</p></section>
@else<form class="card st" method="post" action="{{ route($route) }}">@csrf<h2>Prove it with KES 1</h2>
@if (($test['state'] ?? null) === 'paid')<p class="good" role="status">M-Pesa confirmed the payment. The number, keys and passkey all work.</p>
@elseif ($test)<p class="err" role="alert">{{ $test['reason'] }}</p>@endif
<p class="s">Sends a real prompt for KES 1 to your phone. The shilling goes to {{ $to }}. This is the only way to be sure the passkey is right.</p>
@unless ($reachable)<p class="note">This works only on the live website, because Safaricom needs an https address.</p>@endunless
<label>M-Pesa number<input name="test_phone" id="test_phone" type="tel" inputmode="tel" value="{{ old('test_phone') }}" placeholder="07XX XXX XXX" required></label><button class="btn" @disabled(! $reachable)>Send the KES 1 prompt</button></form>@endif
