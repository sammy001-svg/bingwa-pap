@extends('layouts.portal')
@section('title', 'Website')
@section('sub', 'How visitors to the public website reach your team.')
@section('actions')<a class="btn alt" href="{{ route('home') }}" target="_blank" rel="noopener"><x-icon name="globe"/>Open the website</a>@endsection
@section('content')
<form class="card st" method="post" action="{{ route('admin.website') }}">@csrf<header><div><h2>Your contact numbers</h2><p>Leave a box empty to take that contact off the website. Customers of a shop see the shop's own number, never these.</p></div></header>
<div class="fields"><label>WhatsApp number<input name="support_whatsapp" id="support_whatsapp" inputmode="tel" maxlength="20" placeholder="07XX XXX XXX" value="{{ old('support_whatsapp', \App\Support\Phone::display((string) $numbers['support_whatsapp'])) }}"></label>
<label>Number to call<input name="support_phone" id="support_phone" inputmode="tel" maxlength="20" placeholder="07XX XXX XXX" value="{{ old('support_phone', \App\Support\Phone::display((string) $numbers['support_phone'])) }}"></label></div>
<div class="row"><button class="btn">Save</button><span class="s">WhatsApp shows as a round button. Both numbers show at the bottom of the website, and the call number is in the PDF guide.</span></div></form>
@endsection
