@extends('layouts.app')
@section('title', 'My account')
@section('content')
<div class="band page"><div class="in st"><h2>Hello, {{ auth()->user()->name }}</h2><p>Signed in as {{ \App\Support\Phone::display(auth()->user()->phone) }}</p>
<div class="card st"><h3>Buy from an agent's poster</h3><p>Pay the exact price to the Paybill or Till on your agent's poster. The bundle arrives by itself, with an SMS receipt.</p></div></div></div>
@endsection
