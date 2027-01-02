@extends('layouts.app')
@section('title', 'Open your shop')
@section('body', 'night')
@section('content')
<div class="band page"><form class="card st narrow" method="post" action="{{ route('account') }}">@csrf
<h1 class="h2">Open your shop</h1>@include('partials.messages')
<p>Hello {{ auth()->user()->name }}. Your account is ready, it only needs a shop. Fill in these two and your portal opens. Selling starts once our team has approved your shop.</p>
@include('partials.shop-fields')
<button class="btn w">Open my shop</button></form></div>
@endsection
