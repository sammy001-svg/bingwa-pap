@if (session('status'))<p class="good" role="status">{{ session('status') }}</p>@endif
@if ($errors->any())<div class="err" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
