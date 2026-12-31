{{-- needs: $seo with title, about, path, image and alt; may have data. See App\Support\Seo. --}}
@use('App\Support\Seo')
@php($picture = Seo::link("img/{$seo['image']}.png").'?v='.(int) @filemtime(public_path("img/{$seo['image']}.png")))
<title>{{ $seo['title'] }} | Bingwa Pap</title>
<meta name="description" content="{{ $seo['about'] }}">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="{{ Seo::link($seo['path']) }}">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Bingwa Pap">
<meta property="og:locale" content="en_GB">
<meta property="og:url" content="{{ Seo::link($seo['path']) }}">
<meta property="og:title" content="{{ $seo['title'] }}">
<meta property="og:description" content="{{ $seo['about'] }}">
<meta property="og:image" content="{{ $picture }}">
<meta property="og:image:type" content="image/png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="{{ $seo['alt'] }}">
<meta name="twitter:card" content="summary_large_image">
@if ($seo['path'] === '/')@foreach (['google_code' => 'google-site-verification', 'bing_code' => 'msvalidate.01'] as $name => $tag)@if ($code = \App\Models\Setting::read($name))<meta name="{{ $tag }}" content="{{ $code }}">
@endif @endforeach @endif
@isset($seo['data'])<script type="application/ld+json">{!! Seo::json($seo['data']) !!}</script>@endisset

