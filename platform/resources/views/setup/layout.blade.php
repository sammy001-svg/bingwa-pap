@php
$steps = \App\Http\Controllers\SetupController::STEPS;
$names = array_keys($steps);
$now = $step === 'done' ? count($names) : array_search($step, $names, true);
$reached ??= count($names);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title') | Bingwa Pap installer</title>
<meta name="theme-color" content="#07120D">
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Gabarito:wght@600;700;800&display=swap">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v={{ filemtime(public_path('css/portal.css')) }}">
<link rel="stylesheet" href="{{ asset('css/setup.css') }}?v={{ filemtime(public_path('css/setup.css')) }}">
</head>
<body class="setup">
<header class="steps">@include('partials.logo')
<ol>@foreach ($names as $i => $name)
<li @class(['done' => $i < $now, 'now' => $i === $now]) @if ($i === $now) aria-current="step" @endif><span>@if ($i < $now)<x-icon name="check"/>@else{{ $i + 1 }}@endif</span>
@if ($step !== 'done' && $i !== $now && $i <= $reached && $i > 0)<a href="{{ route('setup', ['step' => $name]) }}">{{ $steps[$name] }}</a>@else<b>{{ $steps[$name] }}</b>@endif</li>@endforeach</ol></header>
<main id="main"><section class="card st">@yield('content')</section>
<p class="s end">@yield('foot', 'Nothing is live until the last step. Your answers stay on this server.')</p></main>
<script src="{{ asset('js/setup.js') }}?v={{ filemtime(public_path('js/setup.js')) }}" defer></script>
</body>
</html>
