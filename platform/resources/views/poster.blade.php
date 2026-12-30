@php
$u = $p['scale'];
$n = fn ($v) => round($v, 2);
$icons = [
    'data' => '<circle r="13"/><path d="M-13 0h26M0-13c7 7 7 19 0 26M0-13c-7 7-7 19 0 26"/>',
    'tunukiwa' => '<path d="M-12-3h24v14h-24zM-14-9h28v6h-28zM0-9v20M0-9c-4 0-7-1-7-4s4-4 7 4c3-8 7-7 7-4s-3 4-7 4z"/>',
    'minutes' => '<path d="M-10-13h5l3 7-4 3a17 17 0 0 0 9 9l3-4 7 3v5a4 4 0 0 1-4 4A22 22 0 0 1-14-9a4 4 0 0 1 4-4z"/>',
    'sms' => '<path d="M-13-11h26v18h-13l-7 6v-6h-6zM-7-4h14M-7 1h8"/>',
    'how' => '<path d="M-14-11h5l4 15h14l4-11h-20"/><circle cx="-3" cy="10" r="2"/><circle cx="8" cy="10" r="2"/>',
];
@endphp
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1080 1440" width="1080" height="1440" font-family="G, Gabarito, Arial, sans-serif" font-weight="800">
<defs><style>@@font-face{font-family:G;font-weight:400 900;src:url(data:font/woff2;base64,{{ $font }}) format("woff2")}</style>
<linearGradient id="deep" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#0B9A54"/><stop offset=".5" stop-color="#077040"/><stop offset="1" stop-color="#0B3B2A"/></linearGradient>
<linearGradient id="btn" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#0C9450"/><stop offset="1" stop-color="#05592F"/></linearGradient>
<radialGradient id="glow"><stop offset="0" stop-color="#8BE36B" stop-opacity=".75"/><stop offset="1" stop-color="#8BE36B" stop-opacity="0"/></radialGradient>
<pattern id="dots" width="16" height="16" patternUnits="userSpaceOnUse"><circle cx="4" cy="4" r="1.700" fill="#CFE0D6"/></pattern>
<clipPath id="right"><path d="M600 0H1080V1440H520C590 1200 560 1000 545 800C525 540 600 300 600 0Z"/></clipPath></defs>
<rect width="1080" height="1440" fill="#fff"/><rect width="560" height="420" fill="url(#dots)" opacity=".7"/>
<path d="M600 0H1080V1440H520C590 1200 560 1000 545 800C525 540 600 300 600 0Z" fill="url(#deep)"/>
<g clip-path="url(#right)">@include('partials.poster-art')</g>
<path d="M600 0C600 300 525 540 545 800C560 1000 590 1200 520 1440" fill="none" stroke="#FFB800" stroke-width="7"/>
{{-- Shop name and message --}}
@foreach ($p['title'] as $i => $line)<text x="36" y="{{ $n($line['y']) }}" font-size="{{ $n($line['size']) }}" fill="{{ $i % 2 ? '#088045' : '#0B3B2A' }}">{{ $line['text'] }}</text>@endforeach

<rect x="32" y="{{ $n($p['slogan']['y']) }}" width="500" height="50" rx="25" fill="#D92D12"/><text x="282" y="{{ $n($p['slogan']['y'] + 25 + $p['slogan']['size'] * .35) }}" font-size="{{ $p['slogan']['size'] }}" fill="#fff" text-anchor="middle">{{ $p['slogan']['text'] }}</text>
{{-- Deals --}}
@foreach ([...$p['boxes'], ['how' => true] + $p['how']] as $box)@php($how = isset($box['how']))
<g transform="translate(32 {{ $n($box['y']) }})"><rect x="8" y="{{ $n(20 * $u) }}" width="500" height="{{ $n($box['height'] - 20 * $u) }}" rx="{{ $n(18 * $u) }}" fill="#fff" stroke="#088045" stroke-width="2"/>
<path d="M{{ $n(24 * $u) }} 0H{{ $n(400 * $u) }}L{{ $n(372 * $u) }} {{ $n(42 * $u) }}H{{ $n(24 * $u) }}Z" fill="url(#btn)" stroke="url(#btn)" stroke-width="4" stroke-linejoin="round"/>
<circle cx="{{ $n(28 * $u) }}" cy="{{ $n(23 * $u) }}" r="{{ $n(31 * $u) }}" fill="#0B3B2A" stroke="#fff" stroke-width="3"/><g transform="translate({{ $n(28 * $u) }} {{ $n(23 * $u) }}) scale({{ $n($u * 1.05) }})" fill="none" stroke="#fff" stroke-width="2.600" stroke-linecap="round" stroke-linejoin="round">{!! $icons[$how ? 'how' : $box['kind']->value] !!}</g>
<text x="{{ $n(74 * $u) }}" y="{{ $n(31 * $u) }}" font-size="{{ $n(28 * $u) }}" fill="#fff">{{ $how ? 'HOW TO BUY' : Str::upper(Str::after($box['kind']->label(), 'Talk ')).' DEALS' }}</text>
@if ($how)@foreach ($box['steps'] as $i => $step)@php($y = (48 + 27 * $i + 20) * $u)<circle cx="{{ $n(8 + 24 * $u) }}" cy="{{ $n($y) }}" r="{{ $n(11 * $u) }}" fill="#088045"/><text x="{{ $n(8 + 24 * $u) }}" y="{{ $n($y + 5.5 * $u) }}" font-size="{{ $n(16 * $u) }}" fill="#fff" text-anchor="middle">{{ $i + 1 }}</text><text x="{{ $n(8 + 44 * $u) }}" y="{{ $n($y + 7 * $u) }}" font-size="{{ $step['size'] }}" font-weight="700" fill="#0B3B2A">{{ $step['text'] }}</text>@endforeach
@else @if ($box['note'])<text x="{{ $n(8 + 16 * $u) }}" y="{{ $n(70 * $u + 2) }}" font-size="{{ $n(19 * $u) }}" fill="#C42A10">{{ $box['note'] }}</text>@endif
@foreach ($box['rows'] as $row)@php($y = $row['y'] - $box['y'])<rect x="{{ $n(8 + 14 * $u) }}" y="{{ $n($y) }}" width="{{ $n(126 * $u) }}" height="{{ $n(29 * $u) }}" rx="{{ $n(7 * $u) }}" fill="url(#btn)"/><text x="{{ $n(8 + 77 * $u) }}" y="{{ $n($y + 22.5 * $u) }}" font-size="{{ \App\Support\Poster::fit($row['price'], 112 * $u, 23 * $u) }}" fill="#fff" text-anchor="middle">{{ $row['price'] }}</text><text x="{{ $n(8 + 150 * $u) }}" y="{{ $n($y + 22.5 * $u) }}" font-size="{{ $n(23 * $u) }}" fill="#0B3B2A">=</text><text x="{{ $n(8 + 176 * $u) }}" y="{{ $n($y + 14.5 * $u + $row['size'] * .35) }}" font-size="{{ $row['size'] }}" fill="#0B3B2A" xml:space="preserve">{{ $row['text'] }}</text>@endforeach @endif</g>
@endforeach
{{-- Promise --}}
<g transform="translate(640 868)"><rect width="404" height="104" rx="22" fill="#0B3B2A" stroke="#4CC96F" stroke-width="3"/><path d="M26 34l8 9 15-19" fill="none" stroke="#FFB800" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/><text x="58" y="42" font-size="22" fill="#fff">FAST • RELIABLE • AFFORDABLE</text><rect x="16" y="56" width="372" height="36" rx="9" fill="#D92D12"/><text x="202" y="83" font-size="25" fill="#fff" text-anchor="middle">STAY CONNECTED, ALWAYS!</text></g>
{{-- Where to pay --}}
<g transform="translate(560 996)"><rect width="492" height="292" rx="28" fill="#0B3B2A" stroke="#4CC96F" stroke-width="4"/><path d="M12 82V38a26 26 0 0 1 26-26H454a26 26 0 0 1 26 26V82Z" fill="#fff"/><text x="246" y="66" font-size="50" fill="#088045" text-anchor="middle">LIPA NA M-PESA</text>
<text x="246" y="117" font-size="25" fill="#fff" text-anchor="middle">{{ $p['till'] ? 'BUY GOODS, TILL NUMBER' : 'PAYBILL NUMBER' }}</text>
@php($w = min(66, 456 / count($p['digits']) - 6))@php($x = 246 - (count($p['digits']) * ($w + 6) - 6) / 2)
@foreach ($p['digits'] as $i => $digit)<rect x="{{ $n($x + $i * ($w + 6)) }}" y="132" width="{{ $n($w) }}" height="68" rx="11" fill="#fff"/><text x="{{ $n($x + $i * ($w + 6) + $w / 2) }}" y="184" font-size="52" fill="#0B3B2A" text-anchor="middle">{{ $digit }}</text>@endforeach

<text x="246" y="228" font-size="19" font-weight="700" fill="#CFE5DA" text-anchor="middle">{{ $p['till'] ? 'THE NUMBER THAT PAYS GETS THE DEAL' : 'ACCOUNT: THE PHONE NUMBER TO GET THE DEAL' }}</text><text x="246" y="{{ $n(257 + $p['name']['size'] * .35) }}" font-size="{{ $p['name']['size'] }}" fill="#fff" text-anchor="middle">{{ $p['name']['text'] }}</text></g>
{{-- Contact --}}
<g transform="translate(560 1304)"><rect width="492" height="78" rx="39" fill="#fff"/><circle cx="42" cy="39" r="31" fill="url(#btn)"/><g transform="translate(42 39) scale(1.150)" fill="none" stroke="#fff" stroke-width="2.800" stroke-linejoin="round">{!! $icons['minutes'] !!}</g><text x="90" y="27" font-size="20" fill="#0B3B2A">CUSTOMER CARE</text><text x="90" y="67" font-size="46" fill="#088045">{{ $p['contact'] }}</text></g>
<rect y="1398" width="1080" height="42" fill="#072A1E"/><text x="36" y="1425" font-size="18" font-weight="600" fill="#CFE5DA">Independent shop. Not made by or affiliated with Safaricom.</text>
<g transform="translate(900 1404) scale(.48)" fill="none" stroke-width="8" stroke-linecap="round"><path d="M21 24v32" stroke="#fff"/><circle cx="35" cy="26" r="14" stroke="#fff"/><path d="M35 12a14 14 0 0 1 0 28" stroke="#FF5A3C"/></g><text x="932" y="1426" font-size="20" fill="#fff">Bingwa Pap</text>
</svg>
