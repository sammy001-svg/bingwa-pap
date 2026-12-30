@extends('layouts.app')
@section('body', 'site')
@php
use App\Support\{Contact, Seo};
$chat = Contact::whatsapp('Hi, I want to sell with Bingwa Pap');
$questions = [
    ["Do I need to be a Bingwa Sokoni agent?", "Yes. Your own Safaricom line must be able to sell Bingwa bundles through *180#. The app works through that menu for you."],
    ["Does it work with Send Money or Pochi la Biashara?", "No. Use a Till or Paybill. M-Pesa hides part of the payer's number in Send Money and Pochi messages, so nobody can tell who should get the bundle."],
    ["What if a bundle is not available?", "The order is marked failed and shows what Safaricom said, so you can send it again or return the money. We never send a different bundle."],
    ["How do I pay for Bingwa Pap?", "With tokens. Each delivered order uses $each ".Str::plural('token', $each).", and failed orders are free. You buy tokens in your portal with an M-Pesa prompt.".($plans ? ' If you sell a lot, buy an unlimited plan instead: for its days, orders use no tokens.' : '').($gift ? ' Every approved shop starts with '.number_format($gift).' free '.Str::plural('token', $gift).'.' : '')],
    ["Who receives my customers' money?", "You do. Customers pay your own Till or Paybill, and the money never passes through us."],
    ["Can a customer buy for another person?", "Yes, with a Paybill. They type that person's phone number as the account number. With a Till, the bundle goes to the number that paid."],
    ["What if I change phones?", "Your prices, orders and tokens are kept in your portal, not on the phone. Install the app on the new phone, pair it with a new code and remove the old one."],
    ["What if the phone switches off in the middle of a sale?", "The order is marked \"Check first\", so the same customer is not served twice."],
    ["What if a customer reverses the payment?", "If the bundle has not been sent, the order is cancelled."],
];
$seo = Seo::home() + ['data' => ['@graph' => [
    Seo::us(),
    ['@type' => 'WebSite', '@id' => Seo::link('/#site'), 'name' => 'Bingwa Pap', 'url' => Seo::link('/'), 'publisher' => ['@id' => Seo::link('/#us')]],
    ['@type' => 'FAQPage', '@id' => Seo::link('/#faq'), 'mainEntity' => array_map(fn ($one) => ['@type' => 'Question', 'name' => $one[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $one[1]]], $questions)],
]]];
@endphp
@section('content')
<div class="band hero"><svg class="art" viewBox="0 0 600 600" fill="none" aria-hidden="true"><circle cx="330" cy="300" r="235" stroke="#0A7340" stroke-width="66"/><path d="M330 65a235 235 0 1 1-203 353" stroke="#FF5A3C" stroke-width="66" stroke-linecap="round"/><circle cx="330" cy="300" r="150" stroke="#0A7340" stroke-width="44"/><path d="M330 150a150 150 0 0 1 130 225" stroke="#FFB800" stroke-width="44" stroke-linecap="round"/></svg>
<div class="in"><div class="st"><p class="tag">For Bingwa Sokoni agents</p><h1>Your Paybill sells bundles while you rest</h1><p class="lead">Customers pay your Till or Paybill. Your phone reads the payment, dials *180# and sends the exact data, minutes or SMS, even while you sleep.</p>
<div class="row"><a class="btn" style="background:var(--ink)" href="{{ route('register', ['type' => 'agent']) }}">Open my shop</a><a class="btn alt" href="#download">Download the app</a>@if ($chat)<a class="btn ghost" href="{{ $chat }}" target="_blank" rel="noopener"><x-icon name="whatsapp"/>Talk to us on WhatsApp</a>@endif</div>
<ul class="ticks"><li><x-icon name="check"/>Works day and night</li><li><x-icon name="check"/>No USSD codes to type</li><li><x-icon name="check"/>SMS receipt for customers</li></ul></div>
<div class="card st" id="demo"><div class="row sp"><h2 class="h3">One sale, start to finish</h2><small>Example</small></div>
<div class="dial" style="max-width:230px"><span id="dial"></span><div><b id="ds"></b></div></div>
<ol class="t" id="tl"></ol></div></div></div>

<section class="band" id="how"><div class="in"><h2>What happens when a customer pays</h2><p class="lead">Put your prices on a poster, such as KES 20 for 1GB, 1 hour. The customer pays your Till or Paybill exactly that amount. The rest happens by itself.</p>
<ol class="flow">
<li><span data-ring="25,#FFB800"></span><div><h3>Customer pays</h3><p>KES 20 to your Till or Paybill, on M-Pesa.</p></div></li>
<li><span data-ring="50,#FF5A3C"></span><div><h3>Payment is read</h3><p>We see the amount and the number to serve. Only real M-Pesa payments count.</p></div></li>
<li><span data-ring="75,#088045"></span><div><h3>Bundle is bought</h3><p>Your phone dials *180# and picks exactly 1GB, 1 hour for that number.</p></div></li>
<li><span data-ring="100,#12B76A"></span><div><h3>Customer gets it</h3><p>The bundle arrives, then an SMS receipt with the M-Pesa code.</p></div></li></ol>
<div class="grid aside"><p><b>Network busy?</b> The phone waits and tries again by itself, up to five times.</p><p><b>Amount not on your list?</b> The order waits for you to choose a bundle or return the money.</p><p><b>Bundle not available?</b> We never send a different one. The order shows you the reason.</p></div></div></section>

<section class="band mango"><div class="in tk"><div class="st"><h2>Start selling in 4 steps</h2><p class="lead">Set up once, then share your poster.@if ($gift) Every approved shop starts with {{ number_format($gift) }} free {{ Str::plural('token', $gift) }}.@endif</p><div class="row"><a class="btn" style="background:var(--ink)" href="{{ route('register', ['type' => 'agent']) }}">Open my shop</a><a class="btn alt" href="{{ route('guide') }}">Read the guide</a></div></div>
<ol class="card steps"><li><div><h3>Create your shop</h3><p>Your shop name, phone number and Till or Paybill. We check each new shop before it can sell.</p></div></li>
<li><div><h3>Get the app</h3><p>Install <a href="{{ route('app') }}">Pap Seller</a> on the phone with your Bingwa Sokoni line, and pair it with a code.</p></div></li>
<li><div><h3>Add your offers</h3><p>Choose from the ready list of data, minutes and SMS bundles, and set your own prices.</p></div></li>
<li><div><h3>Switch on selling</h3><p>Allow what the app asks for, keep tokens in your shop, and you are live.</p></div></li></ol></div></section>

<section class="band" id="features"><div class="in"><h2>Everything a bundle shop needs</h2>
<div class="shows">
<figure><div class="shot"><img src="{{ asset('img/example-poster.webp') }}" width="720" height="960" loading="lazy" alt="Example poster with a shop name, bundle prices, Paybill number and customer care number"></div><figcaption><h3>A poster made for you</h3><p>Your shop name, prices and Till fill themselves in. Print it or send it on WhatsApp.</p></figcaption></figure>
<figure><div class="shot"><img src="{{ asset('img/example-shop.webp') }}" width="720" height="960" loading="lazy" alt="Example shop page where a customer enters a number, picks a bundle and pays with M-Pesa"></div><figcaption><h3>Your own page to sell from</h3><p>Customers pick a bundle and pay with an M-Pesa prompt. Nobody types a wrong amount.</p></figcaption></figure>
<figure><div class="shot"><img src="{{ asset('img/example-portal.webp') }}" width="720" height="960" loading="lazy" alt="Example of the agent portal with sales, delivered orders, customers and success rate"></div><figcaption><h3>Reports in any browser</h3><p>See sales, orders and returning customers, on a phone or a computer.</p></figcaption></figure></div>
<div class="feats">
<div><x-icon name="target"/><h3>Exact bundle, every time</h3><p>The size and time the customer paid for, never a different offer.</p></div>
<div><x-icon name="refresh"/><h3>Tries again by itself</h3><p>When the network is busy it waits and tries again, then shows you anything that needs you.</p></div>
<div><x-icon name="chat"/><h3>SMS receipts</h3><p>Customers get a friendly message with their name, the bundle and the M-Pesa code.</p></div>
<div><x-icon name="phone"/><h3>Several phones, one shop</h3><p>Sell from more than one Bingwa Sokoni line at the same time.</p></div>
<div><x-icon name="tag"/><h3>Data, minutes and SMS</h3><p>Sell all three from one poster, at prices you set.</p></div>
<div><x-icon name="shield"/><h3>Safe by design</h3><p>Reversed payments are caught, nobody is served twice, and a lost phone can be removed at once.</p></div></div></div></section>

<section class="band dark many"><div class="in tk"><div class="st"><h2>One Paybill, many selling phones</h2><p class="lead">Pair a phone for each Bingwa Sokoni line you have. Every order goes to one free phone, so the same order is never sent twice.</p>
<ul class="ticks tall"><li><x-icon name="check"/>Add or remove a phone at any time</li><li><x-icon name="check"/>{{ $each }} {{ Str::plural('token', $each) }} for each delivered order, whichever phone sends it</li><li><x-icon name="check"/>Failed orders use no tokens</li>@if ($plans)<li><x-icon name="check"/>Selling a lot? An unlimited plan covers every order for its days</li>@endif</ul></div>
<div><h3>How payments reach your shop</h3><dl class="ways"><div><dt>M-Pesa message</dt><dd>Your paired phone reads it</dd></div><div><dt>Straight from Safaricom</dt><dd>Even if the message is late</dd></div><div><dt>M-Pesa prompt</dt><dd>Customer pays on your page</dd></div><div><dt>Internet is off</dt><dd>Saved on the phone, sent later</dd></div></dl></div></div></section>

<section class="band hero get" id="download"><svg class="art" viewBox="0 0 600 600" fill="none" aria-hidden="true"><circle cx="330" cy="300" r="235" stroke="#0A7340" stroke-width="66"/><circle cx="330" cy="300" r="120" stroke="#0A7340" stroke-width="44"/></svg>
<div class="in"><div><h2>Get the app</h2><p class="lead">Tap the button on your phone, or scan the code with the phone's camera. You need Android 7 or newer.</p></div>
<div class="apps"><div class="card"><span class="qr">{!! \App\Support\Qr::svg(route('app'), 'QR code that opens the Pap Seller download page') !!}</span><div class="st"><span class="pill Delivered">On every selling phone</span><h3>Pap Seller</h3><p>Reads payments and sends the bundles from your Bingwa Sokoni line.</p>@include('partials.get-app')</div></div>
<div class="card"><span class="qr">{!! \App\Support\Qr::svg(route('login'), 'QR code that opens the agent portal') !!}</span><div class="st"><span class="pill Checking">Nothing to install</span><h3>Agent portal</h3><p>See orders, set prices, make your poster and buy tokens, from any browser.</p><p><a class="btn" href="{{ route('login') }}">Open the portal</a></p></div></div></div>
<ol class="grid aside"><li><b>1. Download</b> Tap the button or scan the code.</li><li><b>2. Allow the install</b> Android may ask to allow installs from your browser. Allow it once.</li><li><b>3. Pair and sell</b> Type the pairing code from your portal, under Phones.</li></ol>
<div class="row"><a class="btn alt" href="{{ route('guide') }}"><x-icon name="save"/>How it works guide (PDF)</a><a class="btn ghost" href="{{ route('app') }}">See every install step</a></div></div></section>

<section class="band" id="faq"><div class="in tk ask"><div class="st"><h2>Good to know</h2>@if ($chat)<p>Did not find your answer?</p><p><a class="btn" href="{{ $chat }}" target="_blank" rel="noopener"><x-icon name="whatsapp"/>Ask us on WhatsApp</a></p>@endif</div><div>
@foreach ($questions as [$question, $answer])<details @if ($loop->first) open @endif><summary>{{ $question }}</summary><p>{{ $answer }}</p></details>
@endforeach</div></div></section>
@endsection
