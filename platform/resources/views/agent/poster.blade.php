@extends('layouts.portal')
@section('title', 'Poster')
@section('sub', 'It fills itself in from your shop. When you change a price or your number, get a new picture here.')
@section('content')
@if ($left)<section class="card empty"><x-icon name="image"/><h3>Your poster is almost ready</h3><p>Finish this first:</p>
<div class="row" style="justify-content:center">@if (in_array('approval', $left))<span class="pill pending">Waiting for our team to approve your shop</span>@endif @if (in_array('number', $left))<a class="btn" href="{{ route('agent.settings') }}">Add your Paybill or Till</a>@endif @if (in_array('prices', $left))<a class="btn" href="{{ route('agent.offers') }}">Set your prices</a>@endif</div></section>
@else<div class="cols poster"><section class="card sheet"><img id="poster" src="{{ route('agent.poster.picture') }}?{{ time() }}" width="1080" height="1440" alt="Poster for {{ $agent->shop_name }} with your prices, payment number and contact"></section>
<div><section class="card st"><h2>Use it</h2><p class="s">Post the picture on WhatsApp and Facebook, or print it for your shop.</p>
<div class="st" data-poster="{{ Str::slug($agent->shop_name) ?: 'shop' }}-poster.png"><button type="button" class="btn wide" data-do="save"><x-icon name="save"/>Download picture</button><button type="button" class="btn alt wide" data-do="share" hidden><x-icon name="chat"/>Share picture</button><button type="button" class="btn alt wide" data-do="print"><x-icon name="print"/>Print</button><p class="err" data-error hidden>The picture could not be made. Reload the page and try again.</p></div></section>
<form class="card st" method="post" action="{{ route('agent.poster') }}">@csrf<h2>Poster details</h2>
<label>Customer care number<input name="contact_phone" id="contact_phone" inputmode="tel" value="{{ old('contact_phone', \App\Support\Phone::display($agent->contact_phone ?? $agent->user->phone)) }}" required></label>
<label>Short message<input name="slogan" id="slogan" maxlength="40" value="{{ old('slogan', $agent->slogan) }}" placeholder="{{ \App\Support\Poster::SLOGAN }}"></label><button class="btn">Save</button>
<p class="s">Shown on your poster and price page. Your <a href="{{ route('agent.offers') }}">prices</a> and <a href="{{ route('agent.settings') }}">payment number</a> are filled in for you.</p></form>
<section class="card st"><h2>Your price page</h2><p class="s">A link that always shows your latest prices.</p><div class="row"><a class="btn alt" href="{{ $agent->posterUrl() }}" target="_blank" rel="noopener"><x-icon name="link"/>Open</a><button type="button" class="btn alt" data-copy="{{ $agent->posterUrl() }}">Copy link</button></div></section></div></div>@endif
@endsection
