@php
use App\Support\Contact;
// A shop's own pages belong to that shop, so its customers are not sent to us.
$ours = ! request()->routeIs('shop', 'buy');
$whatsapp = $ours ? Contact::whatsapp('Hi, I want to sell with Bingwa Pap') : null;
$call = $ours ? Contact::call() : null;
$sections = ['how' => 'How it works', 'features' => 'Features', 'faq' => 'Questions'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
@isset($seo)@include('partials.seo')@else<title>@yield('title') | Bingwa Pap</title>
<meta name="robots" content="noindex">@endisset

<meta name="theme-color" content="#088045">
<link rel="icon" href="{{ asset('favicon.ico') }}" sizes="48x48">
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml" sizes="any">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Gabarito:wght@600;700;800&display=swap">
<link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="@yield('body')">
<a class="skip" href="#main">Skip to content</a>
<header class="top @auth plain @endauth"><div class="in row sp">@include('partials.logo')
<details class="burger"><summary aria-label="Menu"><x-icon name="menu"/></summary></details>
<nav aria-label="Main">
@if ($ours)@foreach ($sections as $id => $label)<a href="{{ route('home') }}#{{ $id }}">{{ $label }}</a>@endforeach @endif

@guest
<a href="{{ route('register', ['type' => 'agent']) }}">Become an agent</a><a href="{{ route('login') }}">Agent login</a>
@else
<a href="{{ route(auth()->user()->role->homeRoute()) }}">{{ auth()->user()->role === \App\Enums\Role::Agent ? 'My shop' : (auth()->user()->role->isStaff() ? 'Control room' : 'My account') }}</a>
<form method="post" action="{{ route('logout') }}">@csrf<button>Sign out</button></form>
@endguest
</nav>
@if ($ours)<a class="btn get" href="{{ route('home') }}#download"><x-icon name="save"/>Download</a>@endif
</div></header>
<main id="main">@yield('content')</main>
<footer class="band dark"><div class="in">@if ($ours)<div class="feet"><div class="st">@include('partials.logo')<p class="s">Sells your Bingwa Sokoni bundles by itself, day and night.</p></div>
<div><h2>Website</h2>@foreach ($sections as $id => $label)<a href="{{ route('home') }}#{{ $id }}">{{ $label }}</a>@endforeach<a href="{{ route('home') }}#download">Download</a></div>
<div><h2>Agents</h2><a href="{{ route('login') }}">Agent login</a><a href="{{ route('register', ['type' => 'agent']) }}">Become an agent</a><a href="{{ route('app') }}">Get the agent app</a><a href="{{ route('guide') }}">Guide (PDF)</a></div>
@if ($call || $whatsapp)<div><h2>Talk to us</h2>@if ($call)<a href="tel:+{{ $call }}">Call {{ \App\Support\Phone::display($call) }}</a>@endif @if ($whatsapp)<a href="{{ $whatsapp }}" target="_blank" rel="noopener">Chat on WhatsApp</a>@endif</div>@endif</div>@endif

<p class="s">Independent service. Not made by or affiliated with Safaricom. M-Pesa and Bingwa Sokoni are Safaricom names.</p></div></footer>
@if ($whatsapp)<a class="wa" href="{{ $whatsapp }}" target="_blank" rel="noopener" aria-label="Chat with us on WhatsApp"><x-icon name="whatsapp"/></a>@endif

<script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}" defer></script>
</body>
</html>
