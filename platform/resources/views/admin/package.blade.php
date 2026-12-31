{{-- One line of the price list as a form. $package is new when the line does not exist yet. --}}
@php
$id = $package->id ?? 'new';
$mine = old('item') === (string) $id;
$was = fn ($name, $saved) => $mine ? old($name) : $saved;
$kind = $was('kind', $package->exists && ! $package->isPlan() ? 'tokens' : 'days');
@endphp
<details class="acc" @if ($mine || ($open ?? false)) open @endif><summary><x-plan-icon :plan="$package->isPlan()" :icon="$package->exists ? null : 'plus'"/>
@if ($package->exists)<span class="g"><b>{{ $package->title() }}</b><small>{{ $package->detail($perOrder) }}</small><small>@if ($package->isPlan()) @if ($package->days > 1)KES {{ number_format($package->price_cents / $package->days / 100, 2) }} a day @endif @else KES {{ number_format(($one = $package->price_cents / $package->tokens) / 100, 2) }} each{{ $single && ($cut = (int) round(100 - 100 * $one / $single)) > 0 ? ", $cut% cheaper than one by one" : ($single && $cut < 0 ? ', dearer than one by one' : '') }}@endif</small></span>@unless ($package->is_active)<span class="pill cancelled">Hidden</span>@endunless<b class="cost">{{ \App\Support\Money::kes($package->price_cents) }}</b>
@else<span class="g"><b>Add to the price list</b><small>Unlimited use for some days, or a number of tokens</small></span>@endif<x-icon name="down"/></summary>
<form class="fields pick" method="post" action="{{ route('admin.tokens.package', $package->id) }}">@csrf<input type="hidden" name="item" value="{{ $id }}">
<label>What shops get<select name="kind"><option value="days" @selected($kind === 'days')>Unlimited days</option><option value="tokens" @selected($kind === 'tokens')>Tokens</option></select></label>
<label class="whendays">Days<input name="days" inputmode="numeric" maxlength="3" placeholder="Such as 1, 3, 7 or 30" value="{{ $was('days', $package->days) }}"></label>
<label class="whentokens">Tokens<input name="tokens" inputmode="numeric" maxlength="7" placeholder="Such as 100" value="{{ $was('tokens', $package->tokens ?: '') }}"></label>
<label>Price in KES<input name="price" inputmode="numeric" maxlength="6" placeholder="Such as 200" value="{{ $was('price', $package->exists ? $package->price_cents / 100 : '') }}" required></label>
<label>Name, if you want your own<input name="name" maxlength="40" placeholder="{{ $package->exists ? 'Now: '.$package->title() : 'Such as Weekend special' }}" value="{{ $was('name', $package->name) }}"></label>
<label class="chk"><input type="checkbox" name="is_active" value="1" @checked($was('is_active', $package->is_active))>On sale</label>
<div class="row"><button class="btn sm">{{ $package->exists ? 'Save' : 'Add to the list' }}</button>@if ($package->exists)<button class="btn sm danger" name="_method" value="delete" formnovalidate data-confirm="Take {{ $package->title() }} off the price list? What shops already bought stays theirs.">Remove</button>@endif</div></form></details>
