@extends('layouts.portal')
@section('title', 'Prices')
@section('sub', 'Set your own prices for every deal you sell. The exact amount paid decides what is sent, so every price must be different.')
@section('content')
@if ($bundles->isEmpty())<section class="card empty"><x-icon name="tag"/><h3>No bundles yet</h3><p>Our team has not added any bundles yet.</p></section>
@else<form class="st" method="post" action="{{ route('agent.offers') }}">@csrf
<div class="row sp"><p class="s">Your <a href="{{ route('agent.poster') }}">poster</a> changes with your prices. Leave a price empty to stop selling that bundle.</p><button class="btn">Save prices</button></div>
@foreach (\App\Models\Bundle::byKind($bundles) as $kind => $group)@php($kind = \App\Enums\BundleKind::from($kind))
<section class="card"><header><div class="kind"><span class="av k-{{ $kind->value }}"><x-icon :name="$kind->icon()"/></span><div><h2>{{ $kind->label() }}</h2><p>{{ $group->whereIn('id', $prices->keys())->count() }} of {{ $group->count() }} on sale</p></div></div></header>
<div class="wrap"><table class="stack prices"><thead><tr><th>Bundle</th><th class="r">Customer pays</th><th>Valid for</th><th>Now</th></tr></thead><tbody>
@foreach ($group as $bundle)<tr><td><label for="price-{{ $bundle->id }}">{{ $bundle->name }}</label></td><td class="r"><span class="kes" style="margin-left:auto"><span>KES</span><input name="prices[{{ $bundle->id }}]" id="price-{{ $bundle->id }}" inputmode="numeric" value="{{ old('prices.'.$bundle->id, isset($prices[$bundle->id]) ? $prices[$bundle->id] / 100 : '') }}"></span></td><td>{{ $bundle->validity }}</td><td>@isset($prices[$bundle->id])<span class="pill delivered">On sale</span>@else<span class="pill cancelled">Not sold</span>@endisset</td></tr>@endforeach</tbody></table></div></section>@endforeach
<div class="row"><button class="btn">Save prices</button></div></form>@endif
@endsection
