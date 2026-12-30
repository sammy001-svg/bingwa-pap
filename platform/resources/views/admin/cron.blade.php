@extends('layouts.portal')
@use('App\Support\CronJob')
@section('title', 'Cron job')
@section('sub', 'One line in cPanel that keeps payments, phones and backups looked after when nobody is signed in.')
@section('actions')<a class="btn alt" href="{{ route('admin.cron') }}"><x-icon name="refresh"/>Check again</a>@endsection
@section('content')
@if ($state === 'off')<div class="err"><b>The cron job is not running.</b> {{ $ranAt ? 'It last ran '.$ranAt->diffForHumans().'.' : 'It has never run on this site.' }} Add it in cPanel with the steps below, wait two minutes, then press Check again.</div>
@elseif ($state === 'slow')<div class="note"><b>It should run every minute, but it last ran {{ $ranAt->diffForHumans() }}{{ $gap > 150 ? ' and '.round($gap / 60).' minutes after the time before' : '' }}.</b> Customers may wait longer when a payment needs a second look. In cPanel, set all five boxes to a star.</div>
@else<div class="good"><b>The cron job is running.</b> You have nothing to do here.</div>@endif
<div class="kpis"><x-kpi label="Cron job" icon="clock" :value="['on' => 'Running', 'slow' => 'Too slow', 'off' => 'Off'][$state]" :note="$state === 'on' ? 'as it should be' : 'see the steps below'"/>
<x-kpi label="Last run" icon="refresh" :value="$ranAt ? $ranAt->diffForHumans(short: true) : 'Never'" :note="$ranAt ? $ranAt->format('j M, H:i:s') : 'waiting for cPanel'"/>
<x-kpi label="Time between runs" icon="target" :value="$gap === null ? 'Unknown' : ($gap < 90 ? '1 min' : round($gap / 60).' min')" note="should be 1 min"/>
<x-kpi label="Shops switched on" icon="shop" :value="number_format($open)" note="keep selling day and night"/></div>
<section class="card st"><header><div><h2>Add it in cPanel</h2><p>You do this once. It keeps working after every update.</p></div></header>
@unless (CronJob::knowsPaths())<div class="note"><b>This is a practice computer,</b> so USER below is only an example. Open this page on your live site and the line will be ready to copy.</div>@endunless
<ol class="todo"><li>Sign in to cPanel and open <b>Cron Jobs</b>, under Advanced.</li>
<li>Under Add New Cron Job, open <b>Common Settings</b> and choose <b>Once Per Minute <span class="nb">(* * * * *)</span></b>. All five boxes must show a star.<div class="stars" aria-hidden="true">@foreach (['Minute', 'Hour', 'Day', 'Month', 'Weekday'] as $box)<span><b>*</b>{{ $box }}</span>@endforeach</div></li>
<li>Paste this line in the <b>Command</b> box.<div class="cmd"><code>{{ CronJob::command() }}</code><button class="btn sm" type="button" data-copy="{{ CronJob::command() }}"><x-icon name="list"/>Copy</button></div></li>
<li>Press <b>Add New Cron Job</b>, wait two minutes, then press Check again on this page.</li></ol>
<details class="acc"><summary><span class="g"><b>It still says Off</b></span><x-icon name="down"/></summary><p>Your host may keep PHP in another place. Ask them: "What is the full path of PHP {{ PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION }} for cron jobs?" and put it before the word artisan.</p>
<p>If they do not allow commands, use this line instead. It opens a private address of this site that does the same work. Use one of the two lines, not both, and do not share it.</p>
<div class="cmd"><code>{{ CronJob::webCommand() }}</code><button class="btn sm" type="button" data-copy="{{ CronJob::webCommand() }}"><x-icon name="list"/>Copy</button></div></details></section>
<section class="card"><header><div><h2>What it does</h2><p>Selling itself does not wait for this. The agent's phone asks the site for orders on its own.</p></div></header>
<div class="wrap"><table class="stack"><thead><tr><th>Job</th><th>When</th><th>Result</th><th class="r">Last run</th></tr></thead><tbody>
@foreach ($jobs as [$what, $why, $when, $last])<tr><td><b>{{ $what }}</b><small>{{ $why }}</small></td><td>{{ $when }}</td><td><span class="pill {{ $last ? ($last['ok'] ? 'delivered' : 'failed') : 'cancelled' }}">{{ $last ? ($last['ok'] ? 'Done' : 'Failed') : 'Not yet' }}</span></td><td class="r"><small>{{ $last ? $last['at']->format('j M, H:i') : 'None' }}</small></td></tr>@endforeach</tbody></table></div></section>
@endsection
