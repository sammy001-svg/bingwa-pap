<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>@yield('title') | Bingwa Pap</title>
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml"><link rel="stylesheet" href="{{ asset('css/app.css') }}"></head>
<body><header class="top"><div class="in">@include('partials.logo')</div></header><main><div class="band"><div class="in st"><h1>@yield('title')</h1><p>@yield('text')</p><a class="btn" href="{{ url('/') }}">Go to the home page</a></div></div></main></body></html>
