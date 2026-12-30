@extends('layouts.portal')
@use('App\Support\{Phone, Seo}')
@section('title', 'Website')
@section('sub', 'How people find your website, and how they reach your team.')
@section('actions')<a class="btn alt" href="{{ route('home') }}" target="_blank" rel="noopener"><x-icon name="globe"/>Open the website</a>@endsection
@section('content')
<form class="card st" method="post" action="{{ route('admin.website') }}">@csrf<header><div><h2>Your contact numbers</h2><p>Leave a box empty to take that contact off the website. Customers of a shop see the shop's own number, never these.</p></div></header>
<div class="fields"><label>WhatsApp number<input name="support_whatsapp" id="support_whatsapp" inputmode="tel" maxlength="20" placeholder="07XX XXX XXX" value="{{ old('support_whatsapp', Phone::display((string) $numbers['support_whatsapp'])) }}"></label>
<label>Number to call<input name="support_phone" id="support_phone" inputmode="tel" maxlength="20" placeholder="07XX XXX XXX" value="{{ old('support_phone', Phone::display((string) $numbers['support_phone'])) }}"></label></div>
<div class="row"><button class="btn">Save</button><span class="s">WhatsApp shows as a round button. Both numbers show at the bottom of the website, and the call number is in the PDF guide.</span></div></form>
<div class="half"><form class="card st" method="post" action="{{ route('admin.website.search') }}">@csrf<header><div><h2>Google and shared links</h2><p>The words people see before they open your website. Every other page has its own words already.</p></div></header>
<label>Title of the home page<input name="seo_title" id="seo_title" maxlength="{{ Seo::TITLE_MAX }}" value="{{ old('seo_title', $seo['title']) }}"></label>
<label>Description of the home page<textarea name="seo_about" id="seo_about" rows="4" maxlength="{{ Seo::ABOUT_MAX }}">{{ old('seo_about', $seo['about']) }}</textarea></label>
<p class="s">Empty a box to go back to our words. Google usually cuts off longer ones, so the boxes stop at {{ Seo::TITLE_MAX }} and {{ Seo::ABOUT_MAX }} letters.</p>
<label>Google Search Console code<input name="google_code" id="google_code" maxlength="300" value="{{ old('google_code', $codes['google_code']) }}" placeholder="Paste the code or the whole tag" spellcheck="false" autocapitalize="none"></label>
<label>Bing Webmaster code<input name="bing_code" id="bing_code" maxlength="300" value="{{ old('bing_code', $codes['bing_code']) }}" placeholder="Paste the code or the whole tag" spellcheck="false" autocapitalize="none"></label>
<button class="btn">Save</button></form>
<div class="st" style="gap:22px"><section class="card st"><header style="margin:0"><div><h2>How it looks</h2><p>In Google, and when somebody sends your link on WhatsApp.</p></div></header>
<div class="found"><small>{{ preg_replace('#^https?://#', '', rtrim(Seo::link('/'), '/')) }}</small><b>{{ $seo['title'] }} | Bingwa Pap</b><p>{{ $seo['about'] }}</p></div>
<div class="found share"><img src="{{ asset('img/share.png') }}" width="1200" height="630" alt="{{ $seo['alt'] }}"><div><b>{{ $seo['title'] }}</b><p>{{ Str::limit($seo['about'], 90) }}</p></div></div>
<p class="s">WhatsApp and Facebook remember a link they have seen before, so a change can take some days to show there.</p></section>
<section class="card st"><header style="margin:0 0 6px"><h2>Tell Google about your pages</h2></header>
<ol class="todo"><li>Open <a href="https://search.google.com/search-console" target="_blank" rel="noopener">Google Search Console</a> and add your website as <b>URL prefix</b>: {{ rtrim(Seo::link('/'), '/') }}</li><li>Choose <b>HTML tag</b>, copy the tag, paste it in the box on this page and save. Then press <b>Verify</b> at Google.</li><li>In Search Console open <b>Sitemaps</b> and send this address.<br><button class="btn alt sm" type="button" data-copy="{{ Seo::link('sitemap.xml') }}"><x-icon name="link"/>Copy the sitemap address</button></li></ol>
<p class="s">The sitemap lists {{ $pages }} {{ Str::plural('page', $pages) }} now. New shops are added by themselves.</p></section></div></div>
@endsection
