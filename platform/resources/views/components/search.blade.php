@props(['filter', 'route'])
<form class="inline" method="get" action="{{ route($route) }}" role="search">@if ($filter->status)<input type="hidden" name="status" value="{{ $filter->status }}">@endif
<label style="flex:1 1 240px">Search<input type="search" name="q" value="{{ $filter->search }}" maxlength="60" placeholder="M-Pesa code, name or phone" style="width:100%;max-width:none"></label>
<label>From<input type="date" name="from" value="{{ $filter->from }}"></label><label>To<input type="date" name="to" value="{{ $filter->to }}"></label><button class="btn">Search</button>
@if ($filter->search !== '' || $filter->from || $filter->to)<a class="btn alt" href="{{ route($route, array_filter(['status' => $filter->status])) }}">Clear</a>@endif</form>
