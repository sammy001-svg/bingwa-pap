@extends('layouts.portal')
@section('title', 'Orders')
@section('sub', 'Orders from every shop. Only the shop itself can send again or mark a refund.')
@section('content')
<section class="card"><x-tabs :filter="$filter" :counts="$counts" route="admin.orders"/><x-search :filter="$filter" route="admin.orders"/>
@if ($orders->isEmpty())<div class="empty"><x-icon name="orders"/><h3>No orders found</h3><p>Try another search or tab.</p></div>@else<div style="height:36px"></div>@include('partials.orders')@endif</section>{{ $orders->links('partials.pages') }}
@endsection
