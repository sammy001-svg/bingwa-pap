@php
use App\Enums\{AgentStatus, Role};
$me = auth()->user();
$shop = $me->role === Role::Agent ? $me->agent : null;
$menu = $shop
    ? ['' => ['agent.dashboard' => ['Dashboard', 'home'], 'agent.orders' => ['Orders', 'orders'], 'agent.customers' => ['Customers', 'users']],
       'Your shop' => ['agent.offers' => ['Bundles', 'tag'], 'agent.poster' => ['Poster', 'image'], 'agent.phones' => ['Phones', 'phone'], 'agent.tokens' => ['Tokens', 'coin'], 'agent.mpesa' => ['M-Pesa', 'card'], 'agent.sms' => ['SMS', 'chat'], 'agent.settings' => ['Shop settings', 'shop']]]
    : ['' => ['admin.dashboard' => ['Overview', 'home'], 'admin.orders' => ['Orders', 'orders'], 'admin.agents' => ['Agents', 'users']]
        + ($me->role === Role::Support ? [] : ['admin.tokens' => ['Tokens', 'coin'], 'admin.finance' => ['Finance', 'money']])]
       + ($me->role === Role::Admin ? ['Settings' => ['admin.bundles' => ['Bundles', 'box'], 'admin.mpesa' => ['M-Pesa', 'card'], 'admin.sms' => ['SMS', 'chat'], 'admin.website' => ['Website', 'globe'], 'admin.cron' => ['Cron job', 'clock'], 'admin.audit' => ['Audit log', 'list']]] : []);
$current = ['admin.agent' => 'admin.agents', 'admin.finance.receipt' => 'admin.finance', 'agent.tokens.receipt' => 'agent.tokens', 'agent.bundle' => 'agent.offers', 'agent.bundle.edit' => 'agent.offers'][request()->route()->getName()] ?? request()->route()->getName();
$quick = $shop ? ['agent.dashboard', 'agent.orders', 'agent.offers', 'agent.tokens'] : ['admin.dashboard', 'admin.orders', 'admin.agents', 'admin.tokens'];
$items = array_merge(...array_values($menu));
@endphp
<!DOCTYPE html>
<html lang="en" @if (request()->cookie('theme') === 'light') data-theme="light" @endif>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title') | Bingwa Pap</title>
<meta name="robots" content="noindex">
<meta name="theme-color" content="#07120D">
<link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Figtree:wght@400;500;600;700&family=Gabarito:wght@600;700;800&display=swap">
<link rel="stylesheet" href="{{ asset('css/portal.css') }}?v={{ filemtime(public_path('css/portal.css')) }}">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<aside class="side" id="side">@include('partials.logo')
<nav aria-label="Main">@foreach ($menu as $group => $links)@if ($group)<p>{{ $group }}</p>@endif @foreach ($links as $name => [$label, $icon])<a href="{{ route($name) }}" @if($current === $name) aria-current="page" @endif><x-icon :name="$icon"/>{{ $label }}@if ($badges[$name] ?? 0)<span class="badge">{{ $badges[$name] }}<span class="sr"> waiting</span></span>@endif</a>@endforeach @endforeach</nav>
<div class="push"></div>
@if ($shop)<div class="fuel">@if ($shop->onPlan())<span>Unlimited orders until</span><b class="big">{{ $shop->planEnds() }}</b><a href="{{ route('agent.tokens') }}">Buy more days</a>@else<span>Tokens left</span><b class="big">{{ number_format($shop->tokens) }}</b><a href="{{ route('agent.tokens') }}">Buy tokens</a>@endif</div>@endif</aside>
<button class="shade" id="shade" aria-label="Close menu" hidden></button>
<div class="shell"><header class="bar"><button class="icon" id="open" type="button" aria-label="Open menu" aria-controls="side" aria-expanded="false"><x-icon name="menu"/></button>
<form class="find" method="get" action="{{ route($shop ? 'agent.orders' : 'admin.orders') }}" role="search"><x-icon name="search"/><input type="search" name="q" maxlength="60" aria-label="Search orders" placeholder="Search orders by code, name or phone"></form>
<div class="end"><button class="lamp" id="theme" type="button" aria-label="Change between dark and light" title="Dark or light"><x-icon name="sun" class="sun"/><x-icon name="moon" class="moon"/></button>@if ($shop?->status === AgentStatus::Approved)<form method="post" action="{{ route('agent.selling') }}">@csrf<input type="hidden" name="on" value="{{ $shop->selling_on ? 0 : 1 }}"><button class="switch" id="selling" role="switch" aria-checked="{{ $shop->selling_on ? 'true' : 'false' }}" title="{{ $shop->selling_on ? 'Pause selling' : 'Turn on selling' }}"><i></i>{{ $shop->selling_on ? 'Selling' : 'Paused' }}</button></form>@elseif ($shop?->status === AgentStatus::Pending)<span class="pill pending" title="You can switch on selling once our team has approved your shop">In review</span>@endif
<details class="menu"><summary aria-label="Your account"><span class="av">{{ Str::upper(Str::substr($shop->shop_name ?? $me->name, 0, 1)) }}</span><span><b>{{ $shop->shop_name ?? $me->name }}</b><small>{{ $shop ? $me->name : ucfirst($me->role->value) }}</small></span><x-icon name="down"/></summary>
<div class="drop">@if ($shop)<a href="{{ route('agent.settings') }}"><x-icon name="shop"/>Shop settings</a>@endif<a href="{{ route('home') }}"><x-icon name="globe"/>Bingwa Pap website</a><form method="post" action="{{ route('logout') }}">@csrf<button><x-icon name="out"/>Sign out</button></form></div></details></div></header>
<main id="main"><div class="head"><div><h1>@yield('heading', View::yieldContent('title'))</h1>@hasSection('sub')<p>@yield('sub')</p>@endif</div><div class="row">@yield('actions')</div></div>
@include('partials.messages')
@yield('content')</main>
<footer class="foot">Independent service. Not made by or affiliated with Safaricom.</footer></div>
<nav class="tabbar" aria-label="Quick menu">@foreach ($quick as $name)@isset($items[$name])<a href="{{ route($name) }}" @if($current === $name) aria-current="page" @endif><x-icon :name="$items[$name][1]"/>{{ $items[$name][0] }}@if ($badges[$name] ?? 0)<span class="badge">{{ $badges[$name] }}</span>@endif</a>@endisset @endforeach</nav>
<script src="{{ asset('js/portal.js') }}?v={{ filemtime(public_path('js/portal.js')) }}" defer></script>
</body>
</html>
