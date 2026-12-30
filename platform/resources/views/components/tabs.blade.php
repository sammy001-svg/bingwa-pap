@props(['filter', 'counts', 'route'])
@php($need = collect(\App\Enums\OrderStatus::attention())->sum(fn ($s) => $counts[$s->value] ?? 0))
<nav class="tabs" aria-label="Order status">
<a href="{{ route($route, $filter->query(['status' => ''])) }}" @if($filter->status === '') aria-current="page" @endif>All<span>{{ number_format($counts->sum()) }}</span></a>
<a href="{{ route($route, $filter->query(['status' => 'attention'])) }}" @if($filter->status === 'attention') aria-current="page" @endif>Needs attention<span>{{ number_format($need) }}</span></a>
@foreach (\App\Enums\OrderStatus::cases() as $case)@if (! $case->needsAgent() && (($counts[$case->value] ?? 0) || $filter->status === $case->value))<a href="{{ route($route, $filter->query(['status' => $case->value])) }}" @if($filter->status === $case->value) aria-current="page" @endif>{{ $case->label() }}<span>{{ number_format($counts[$case->value] ?? 0) }}</span></a>@endif @endforeach</nav>
