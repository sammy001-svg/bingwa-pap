@extends('layouts.portal')
@section('title', 'Receipt '.$p->number())
@section('actions')<button type="button" class="btn" data-print><x-icon name="print"/>Print</button>@endsection
@section('content')
<section class="card slip"><div class="row sp"><div class="brand"><svg width="44" height="44" viewBox="0 0 64 64" fill="none" aria-hidden="true"><rect width="64" height="64" rx="17" fill="#0B3B2A"/><path d="M21 27v25" stroke="#fff" stroke-width="8" stroke-linecap="round"/><circle cx="35" cy="26" r="14" stroke="#fff" stroke-width="8"/><path d="M35 12a14 14 0 0 1 0 28" stroke="#FF5A3C" stroke-width="8" stroke-linecap="round"/><circle cx="35" cy="26" r="4" fill="#FFB800"/></svg><b class="big">Bingwa Pap</b></div><span class="pill approved">Paid</span></div>
<div><small>Total paid</small><div class="big" style="font-size:38px">{{ \App\Support\Money::kes($p->price_cents) }}</div></div>
<dl><dt>Receipt</dt><dd>{{ $p->number() }}</dd><dt>Date</dt><dd>{{ $p->reviewed_at->timezone('Africa/Nairobi')->format('j M Y, H:i') }}</dd><dt>Shop</dt><dd>{{ $p->agent->shop_name }}</dd><dt>Phone</dt><dd>{{ \App\Support\Phone::display($p->agent->user->phone) }}</dd><dt>For</dt><dd>{{ $p->days ? $p->words() : number_format($p->tokens).' Bingwa Pap '.Str::plural('token', $p->tokens) }}</dd>@if ($p->ends_at)<dt>Runs until</dt><dd>{{ $p->ends_at->timezone('Africa/Nairobi')->format('j M Y, H:i') }}</dd>@endif<dt>Paid by</dt><dd>M-Pesa{{ $p->receipt ? ', '.$p->receipt : '' }}</dd></dl>
<p class="s">Payment receipt from Bingwa Pap. This is not a tax invoice.</p></section>
@endsection
