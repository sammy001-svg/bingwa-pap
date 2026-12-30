@extends('layouts.portal')
@use('App\Enums\BundleKind')
@section('title', $bundle->exists ? $bundle->title() : 'Add a bundle')
@section('sub', $bundle->exists ? 'Your own bundle. Only your shop sells it.' : 'Sell a bundle that is not on our list. Only your shop sells it.')
@section('actions')<a class="btn alt" href="{{ route('agent.offers') }}">Back to bundles</a>@endsection
@section('content')
@php($steps = old('menu_steps', implode("\n", $bundle->menu_steps ?? [])))
@if ($bundle->exists && ! $bundle->is_active && $bundle->menu_steps)<div class="note"><b>Our team has hidden this bundle.</b> It is not on sale. Contact us if you do not know why.</div>@endif
<div class="cols"><form class="card st" method="post" action="{{ $bundle->exists ? route('agent.bundle.edit', $bundle) : route('agent.bundles') }}">@csrf @if ($bundle->exists)@method('put')@endif
<h2>What you sell</h2>
@if ($sold)<p class="s">Customers already bought {{ $bundle->title() }}, so its name stays as it is. To sell something else, <a href="{{ route('agent.bundle') }}">add a new bundle</a>.</p>
@else<div class="fields"><label>Type<select name="kind" id="kind">@foreach (BundleKind::cases() as $kind)<option value="{{ $kind->value }}" @selected(old('kind', $bundle->kind->value) === $kind->value)>{{ $kind->label() }}</option>@endforeach</select></label>
<label>Bundle<input name="name" id="name" maxlength="30" value="{{ old('name', $bundle->name) }}" placeholder="1GB, 50 minutes or 200 SMS" required></label>
<label>Valid for<input name="validity" id="validity" maxlength="30" value="{{ old('validity', $bundle->validity) }}" placeholder="1 hour" required></label></div>@endif
<div class="fields"><label>Customer pays (KES)<input name="price" id="price" inputmode="numeric" value="{{ old('price', $price ? $price / 100 : '') }}" placeholder="20" @required(! $bundle->exists)></label>
@php($once = old('once_daily', match ($bundle->once_daily) { true => '1', false => '0', default => '' }))<label>One line can buy it<select name="once_daily" id="once_daily"><option value="">Not stated</option><option value="1" @selected((string) $once === '1')>Once a day</option><option value="0" @selected((string) $once === '0')>Many times a day</option></select></label></div>
<p class="s">The amount paid tells us what to send, so every price in your shop must be different.@if ($bundle->exists) Leave it empty to stop selling this bundle.@endif</p>
<h2>How your phone buys it</h2>
@if ($samples->isNotEmpty())<label>Copy the steps of another bundle<select id="sample" data-fill="menu_steps"><option value="">Choose a bundle</option>@foreach ($samples as $other)<option value="{{ implode("\n", $other->menu_steps) }}">{{ $other->title() }}</option>@endforeach</select></label>@endif
<label>Menu steps, one on each line<textarea name="menu_steps" id="menu_steps" rows="6" maxlength="1000" autocapitalize="off" spellcheck="false">{{ $steps }}</textarea></label>
<p class="s"><a href="#finding">How to find the steps</a>. You can leave this empty for now. The bundle goes on sale when its steps are in.</p>
<button class="btn">{{ $bundle->exists ? 'Save bundle' : 'Add bundle' }}</button></form>
<div><section class="card st" id="finding"><h2>Finding the menu steps</h2><ol class="num"><li>On your selling phone, dial <b>*180#</b> and sell this bundle once by hand.</li><li>On each screen, write down the <b>words</b> of the option you choose, not its number.</li><li>Where the menu asks for the customer's number, write <b>{phone}</b>.</li><li>If a screen wants a fixed answer, write it after an equals sign, such as <b>=1</b>.</li></ol>
<div class="note"><b>Example.</b> Your menu may use other words.<br>Bingwa Sokoni<br>Data<br>1GB<br>{phone}</div>
<p class="s">Your phone dials these steps with your own airtime. After saving, buy the bundle once yourself to test it. Our team can see your steps, so we can help.</p></section>
@if ($bundle->exists && ! $sold)<form class="card st" method="post" action="{{ route('agent.bundle.edit', $bundle) }}">@csrf @method('delete')<h2>Remove this bundle</h2><p class="s">Nobody has bought it yet, so it can go completely.</p><button class="btn alt" data-confirm="Remove {{ $bundle->title() }}?">Remove bundle</button></form>@endif</div></div>
@endsection
