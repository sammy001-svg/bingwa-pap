@extends('layouts.portal')
@section('title', 'Orders')
@section('sub', 'Every payment your customers made, and what happened to it.')
@section('actions')@if ($orders->total())<a class="btn alt" href="{{ route('agent.orders.export', $filter->query()) }}"><x-icon name="save"/>Download for Excel</a>@endif @endsection
@section('content')
<section class="card"><x-tabs :filter="$filter" :counts="$counts" route="agent.orders"/><x-search :filter="$filter" route="agent.orders"/>
@if ($orders->isEmpty())<div class="empty"><x-icon name="orders"/><h3>{{ $filter->status === 'attention' ? 'Nothing to fix' : 'No orders found' }}</h3><p>{{ $filter->query() ? 'Try another search or tab.' : 'They appear here as soon as a customer pays.' }}</p></div>@else<div style="height:36px"></div>@include('partials.orders')@endif</section>{{ $orders->links('partials.pages') }}
@endsection
