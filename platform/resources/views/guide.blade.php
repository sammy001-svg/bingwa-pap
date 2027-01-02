{{-- Turned into a PDF by dompdf, which has no flex or grid, so the layout uses tables. --}}
@php
$logo = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64" fill="none"><rect width="64" height="64" rx="17" fill="#0B3B2A"/><path d="M21 27v25" stroke="#fff" stroke-width="8" stroke-linecap="round"/><circle cx="35" cy="26" r="14" stroke="#fff" stroke-width="8"/><path d="M35 12a14 14 0 0 1 0 28" stroke="#FF5A3C" stroke-width="8" stroke-linecap="round"/><circle cx="35" cy="26" r="4" fill="#FFB800"/></svg>');
$qr = fn (string $url) => 'data:image/svg+xml;base64,'.base64_encode(\App\Support\Qr::svg($url));
$tokens = number_format($each).' '.Str::plural('token', $each);
$foot = "Independent service. Not made by or affiliated with Safaricom. M-Pesa and Bingwa Sokoni are Safaricom names.";
@endphp
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>How Bingwa Pap works: a guide for Bingwa Sokoni agents</title><meta name="description" content="How a payment to your Till or Paybill becomes a delivered bundle, and how to set up your shop."><meta name="author" content="Bingwa Pap">
<style>
@@font-face{font-family:Figtree;font-weight:400;src:url("{{ str_replace('\\', '/', resource_path('fonts/figtree-400.ttf')) }}") format("truetype")}
@@font-face{font-family:Figtree;font-weight:700;src:url("{{ str_replace('\\', '/', resource_path('fonts/figtree-600.ttf')) }}") format("truetype")}
@@font-face{font-family:Gabarito;font-weight:400;src:url("{{ str_replace('\\', '/', resource_path('fonts/gabarito-800.ttf')) }}") format("truetype")}
@@page{margin:0}
body{margin:0;font:10.5pt/1.12 Figtree,sans-serif;color:#0B3B2A}
h1,h2,h3{font-family:Gabarito,sans-serif;font-weight:400;margin:0;line-height:1.1}
h1{font-size:31pt}h2{font-size:18pt;margin:20pt 0 8pt}h3{font-size:12.5pt;margin-bottom:3pt}p{margin:0}
.top{background:#088045;color:#fff;padding:28pt 44pt 24pt}.top p{font-size:13pt;margin-top:8pt;width:400pt}
.brand td{vertical-align:middle;font-family:Gabarito,sans-serif;font-size:18pt;padding-right:9pt}
.page{padding:0 44pt}table{border-collapse:separate;border-spacing:0;width:100%}td{vertical-align:top}
.four td{width:25%;padding-right:14pt}.n{display:block;width:30pt;height:25pt;padding-top:5pt;border-radius:9pt;text-align:center;font-family:Gabarito,sans-serif;font-size:15pt;line-height:1.1;margin-bottom:7pt}
.mint{background:#DDF5E7;border-radius:12pt;padding:11pt 15pt;margin-top:14pt}
.steps td{padding:7pt 0;border-bottom:1pt solid #D3E6DB}.steps .n{margin:0;color:#fff;background:#088045}
.get{background:#0B3B2A;color:#fff;border-radius:14pt;padding:16pt 18pt;margin-top:12pt}.get img{width:88pt;height:88pt}.get b{color:#FFB800}
.know td{padding:8pt 12pt 8pt 0;border-bottom:1pt solid #D3E6DB}.know td:first-child{width:150pt;font-weight:700}
.foot{position:absolute;bottom:22pt;left:44pt;right:44pt;font-size:9pt;color:#4F665B}
.next{page-break-before:always;padding-top:38pt}
</style></head><body>
<div class="top"><table class="brand" style="width:auto;margin-bottom:22pt"><tr><td><img src="{{ $logo }}" width="38" height="38" alt=""></td><td>Bingwa Pap</td></tr></table>
<h1>How Bingwa Pap works</h1><p>Your M-Pesa Till or Paybill becomes a bundle shop that serves customers by itself, day and night.</p></div>
<div class="page">
<h2>When a customer pays</h2>
<table class="four"><tr>
<td><span class="n" style="background:#FFB800">1</span><h3>Customer pays</h3><p>The price on your poster, such as KES 20, to your Till or Paybill.</p></td>
<td><span class="n" style="background:#FF5A3C">2</span><h3>Payment is read</h3><p>The amount picks the bundle. Only real M-Pesa payments count.</p></td>
<td><span class="n" style="background:#088045;color:#fff">3</span><h3>Bundle is bought</h3><p>Your phone dials *180# and picks exactly that bundle.</p></td>
<td style="padding-right:0"><span class="n" style="background:#12B76A">4</span><h3>Customer gets it</h3><p>The bundle arrives, then an SMS receipt.</p></td></tr></table>
<p class="mint">We never send a different bundle. When the network is busy, the phone waits and tries again. If a bundle cannot be bought, the order shows you the reason.</p>
<h2>Start selling in 4 steps</h2>
<table class="steps">
<tr><td style="width:44pt"><span class="n">1</span></td><td><h3>Create your shop</h3><p>At {{ $site }}, choose Become an agent. Enter your name, number and shop name. Sign in at once and set it up while we check your shop.</p></td></tr>
<tr><td><span class="n">2</span></td><td><h3>Get the app and pair it</h3><p>Install Pap Seller on the phone with your Bingwa Sokoni line. In the portal, open Phones for a pairing code.</p></td></tr>
<tr><td><span class="n">3</span></td><td><h3>Add your offers</h3><p>In the portal, open Bundles. Set your price for the data, minutes and SMS bundles you sell, or add your own.</p></td></tr>
<tr><td style="border:0"><span class="n">4</span></td><td style="border:0"><h3>Switch on selling</h3><p>Allow what the app asks for, tap Start selling, and switch selling on in the portal. Sell one small bundle to yourself first.</p></td></tr></table>
</div>
<p class="foot">{{ $foot }}</p>
<div class="page next">
<h2 style="margin-top:0">Scan with your phone's camera</h2>
<table class="get"><tr>
<td style="width:102pt"><img src="{{ $qr(route('app')) }}" alt=""></td><td style="width:142pt;padding-right:14pt"><h3>Pap Seller app</h3><p>For every selling phone. Android 7 or newer.</p></td>
<td style="width:102pt"><img src="{{ $qr(route('login')) }}" alt=""></td><td><h3>Agent portal</h3><p>Your orders, prices, poster and tokens.</p></td></tr></table>
<p style="margin-top:9pt">Or type <b>{{ $site }}/app</b> and <b>{{ $site }}/login</b> in the browser. Android may ask to allow installs from your browser. Allow it once.</p>
<h2>Selling from several phones</h2>
<p>Pair a phone for each Bingwa Sokoni line. Every order goes to one free phone, and any paired phone can read the payment messages. If your Till messages go to a phone that you do not sell with, connect M-Pesa in the portal instead. Payments then come straight from Safaricom.</p>
<h2>Good to know</h2>
<table class="know">
<tr><td>Till or Paybill only</td><td>Send Money and Pochi messages hide part of the payer's number, so nobody can tell who should get the bundle.</td></tr>
<tr><td>Tokens</td><td>Each delivered order uses {{ $tokens }}. Failed orders are free. Buy tokens in the portal with an M-Pesa prompt.@if ($plans) An unlimited plan covers every order for its days, without tokens.@endif @if ($gift) Every approved shop starts with {{ number_format($gift) }} free.@endif</td></tr>
<tr><td>Keep the phone ready</td><td>Charging, online, with airtime on the Bingwa line, no screen lock, and nothing left under "things to fix" in the app. You can close the app; it keeps selling. If the phone goes silent, we text you.</td></tr>
<tr><td>Your poster and page</td><td>Open Poster in the portal for a picture with your prices. Your own page lets customers pay with an M-Pesa prompt.</td></tr>
<tr><td>Orders that need you</td><td>Open Orders in the portal to choose a bundle, send it again, or record that you returned the money.</td></tr>
<tr><td style="border:0">Changing phones</td><td style="border:0">Your shop is kept in the portal. Pair the new phone and remove the old one.</td></tr></table>
<p class="mint" style="margin-top:18pt"><b>Need help?</b> @if ($call)Call or text {{ \App\Support\Phone::display($call) }}, or visit {{ $site }}.@else Visit {{ $site }}.@endif</p>
</div>
<p class="foot">{{ $foot }}</p>
</body></html>
