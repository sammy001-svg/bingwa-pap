@extends('setup.layout')
@section('title', 'Start')
@section('content')
<h1>Welcome. Let us set up Bingwa Pap</h1>
<p class="lead">Have these ready: a new, empty database from cPanel, and the client ID, API key and sender ID of your SMS account.</p>
@include('partials.messages')
<h2>This server</h2>
<ul class="list checks">
<li class="ok"><i class="tick on"><x-icon name="check"/></i><span class="g">PHP {{ PHP_VERSION }} and everything it needs</span></li>
<li class="ok"><i class="tick on"><x-icon name="check"/></i><span class="g">The site can save its own files</span></li>
@if (! $top)<li class="bad"><i class="tick">!</i><span class="g">Wrong address<small>Open {{ $address }} with nothing after it, then start again.</small></span></li>@endif
@if ($secure)<li class="ok"><i class="tick on"><x-icon name="check"/></i><span class="g">The connection is private</span></li>
@else<li class="bad"><i class="tick">!</i><span class="g">The padlock is missing<small>You will type passwords here, so the address must start with https. In cPanel, open SSL/TLS Status, tick this address and press Run AutoSSL. Then open <a href="https://{{ $address }}/setup">https://{{ $address }}</a></small></span></li>@endif
<li id="private" aria-live="polite"><i class="tick">…</i><span class="g">Private files are closed to visitors<small>Checking…</small></span></li>
</ul>
<noscript><p class="err">Switch on JavaScript in your browser. The check of your private files needs it.</p></noscript>
<form class="st" method="post" action="{{ route('setup.start') }}" autocomplete="off">@csrf<input type="hidden" name="private" id="private-ok" value="">
<h2>Setup code</h2><label><small>It proves that this server is yours. In cPanel, open File Manager and the folder <b>{{ $folder }}</b>. Click the file <b class="nb">{{ \App\Support\Setup::FILE }}</b>, press <b>View</b>, and copy the code.</small>
<input class="code" name="setup_code" aria-label="Setup code" maxlength="40" placeholder="XXXX-XXXX-XXXX" autocapitalize="characters" spellcheck="false" required></label>
<button class="btn go" id="begin" data-ready="{{ $secure && $top ? 1 : 0 }}" disabled>Start</button></form>
@endsection
