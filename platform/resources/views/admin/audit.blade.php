@extends('layouts.portal')
@section('title', 'Audit log')
@section('sub', 'Who changed what, and when. Entries cannot be edited or deleted. Nairobi time.')
@section('content')
<section class="card">@if ($logs->isEmpty())<div class="empty"><x-icon name="list"/><h3>Nothing recorded yet</h3></div>@else<div class="wrap whole"><table class="stack"><thead><tr><th>Action</th><th>Who</th><th>Details</th><th class="r">When</th></tr></thead><tbody>
@foreach ($logs as $log)<tr><td><b>{{ ucfirst(str_replace(['.', '_'], ' ', $log->action)) }}</b><small>{{ class_basename((string) $log->subject_type) }} {{ $log->subject_id }}</small></td><td>{{ $log->user->name ?? 'Not signed in' }}</td><td class="full">@foreach ($log->details ?? [] as $k => $v)<span class="s">{{ str_replace('_', ' ', $k) }}:</span> {{ $v }}@if (! $loop->last), @endif @endforeach</td><td class="r full"><small>{{ $log->created_at->timezone('Africa/Nairobi')->format('j M Y, H:i:s') }}</small></td></tr>@endforeach</tbody></table></div>@endif</section>{{ $logs->links('partials.pages') }}
@endsection
