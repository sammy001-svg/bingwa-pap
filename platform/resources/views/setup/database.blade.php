@extends('setup.layout')
@section('title', 'Database')
@section('content')
<h1>Connect your database</h1>
<p class="lead">All accounts, orders and tokens are kept here. We make the tables for you.</p>
@include('partials.messages')
<details class="acc" @if (! $errors->any()) open @endif><summary><span class="g"><b>How to make one in cPanel</b></span><x-icon name="down"/></summary>
<ol class="num"><li>Open <b>MySQL Databases</b> (or Manage My Databases).</li><li>Under Create New Database, type <b>bingwa</b> and press Create.</li><li>Under Add New User, type <b>bingwa</b>, press <b>Password Generator</b>, copy the password, and create the user.</li><li>Under Add User To Database, choose both, press Add, tick <b>ALL PRIVILEGES</b> and save.</li></ol></details>
<form class="st" method="post" action="{{ route('setup.database') }}" autocomplete="off" data-busy="Making the tables…">@csrf
<div class="fields two"><label>Database name<input name="database" maxlength="64" value="{{ old('database', $database['database'] ?? '') }}" placeholder="myname_bingwa" spellcheck="false" autocapitalize="none" required autofocus></label>
<label>Database user<input name="username" maxlength="80" value="{{ old('username', $database['username'] ?? '') }}" placeholder="myname_bingwa" spellcheck="false" autocapitalize="none" required></label>
<label>Password of that user<input name="password" type="password" maxlength="200" autocomplete="new-password" data-peek></label>
<label>Database server<input name="host" maxlength="200" value="{{ old('host', isset($database['host']) ? $database['host'].($database['port'] === '3306' ? '' : ':'.$database['port']) : 'localhost') }}" spellcheck="false" autocapitalize="none" required></label></div>
<p class="s">cPanel puts your account name in front of both names. Copy them exactly as cPanel shows them. The server is almost always localhost.</p>
<button class="btn go">Connect and continue</button></form>
@endsection
