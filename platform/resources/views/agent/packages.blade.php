{{-- The price list, as choices. $limit is how many tokens are left to buy, or nothing when there is no limit. --}}
@php
$limit = $limit ?? null;
$why = fn ($package) => match (true) {
    $package->isPlan() && $agent->status !== \App\Enums\AgentStatus::Approved => 'You can buy this once your shop is approved',
    $limit !== null && $package->tokens > $limit => 'Sold out for now',
    default => null,
};
$first = $packages->first(fn ($package) => ! $why($package))?->id;
@endphp
@foreach ($packages as $package)@php($off = $why($package))<label @class(['off' => $off])><input type="radio" name="package_id" value="{{ $package->id }}" @checked(old('package_id', $first) == $package->id) @disabled($off)><x-plan-icon :plan="$package->isPlan()"/><span class="g"><b>{{ $package->title() }}</b><small>{{ $off ?? $package->detail($perOrder) }}</small></span><b class="cost">{{ \App\Support\Money::kes($package->price_cents) }}</b><span class="tick" aria-hidden="true"><x-icon name="check"/></span></label>@endforeach
@if ($each)<label class="any" data-each="{{ $each }}"><input type="radio" name="package_id" value="other" @checked(old('package_id', $first ?? 'other') === 'other')><x-plan-icon :plan="false"/><span class="g"><b>Any number of tokens</b><small>KES {{ number_format($each / 100, 2) }} each</small></span><input type="number" name="amount" min="10" @if ($limit !== null) max="{{ $limit }}" @endif step="1" inputmode="numeric" aria-label="Number of tokens" placeholder="Such as 75" value="{{ old('amount') }}"><output class="cost"></output><span class="tick" aria-hidden="true"><x-icon name="check"/></span></label>@endif
