@extends('setup.layout')
@section('title', 'Confirm')
@section('content')
<h1>{{ $proved ? 'Finish the setup' : 'Check your phone' }}</h1>
<p class="lead">@if ($proved)Your code was right. Press the button to make the site live.@else Shanfix accepted your message to {{ \App\Support\Phone::display($admin['phone']) }}. Type the code to prove that it arrives, because you need one at every sign-in.@endif</p>
@include('partials.messages')
<form class="st" method="post" action="{{ route('setup.finish') }}" data-busy="Finishing…">@csrf
@unless ($proved)<label>6-digit code<input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="000000" required autofocus></label>@endunless
<dl class="sum"><dt>Site address</dt><dd>{{ $address }}</dd><dt>Admin</dt><dd>{{ $admin['name'] }}, {{ \App\Support\Phone::display($admin['phone']) }}</dd><dt>Database</dt><dd>{{ $database['database'] }}</dd><dt>SMS sender</dt><dd>{{ $account['sender'] }}</dd></dl>
<button class="btn go">Finish the setup</button></form>
@unless ($proved)<form class="again" method="post" action="{{ route('setup.again') }}" data-busy="Sending…">@csrf<p class="s">Nothing after two minutes? Check the number and the sender ID, or</p><button class="btn alt sm">Send a new code</button></form>@endunless
@endsection
@section('foot', 'Customers will use the address above. If it is not the right one, open the right one and start there.')
