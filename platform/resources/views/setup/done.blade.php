@extends('setup.layout')
@section('title', 'Ready')
@section('content')
<div class="won"><i class="tick on"><x-icon name="check"/></i><div><h1>Your site is live</h1><p class="lead">Sign in with {{ \App\Support\Phone::display($phone) }} and your password. We text you a code each time.</p></div></div>
<a class="btn go" href="{{ route('login') }}">Sign in as admin</a>
<h2>Do this first: the cron job</h2>
<p class="s">It finishes payments, watches the selling phones and makes backups when nobody is signed in. In cPanel open <b>Cron Jobs</b>, choose <b>Once Per Minute</b>, paste this line as the command, and press Add New Cron Job.</p>
<div class="cmd"><code>{{ $cron }}</code><button class="btn sm" type="button" data-copy="{{ $cron }}"><x-icon name="list"/>Copy</button></div>
<h2>Then, in the control room</h2>
<ol class="num"><li><b>Cron job:</b> check that it says Running.</li><li><b>Website:</b> save your WhatsApp and call numbers.</li><li><b>Bundles:</b> add what your agents sell.</li><li><b>M-Pesa:</b> connect Daraja, so that agents can buy tokens.</li><li><b>Tokens:</b> set your price, packages and daily target.</li></ol>
@endsection
@section('foot', 'The installer has closed itself and cannot be opened again. You can delete the zip file from your server.')
