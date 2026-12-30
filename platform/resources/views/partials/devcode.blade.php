@if (app()->environment('local') && session('dev_code'))<p class="note">Practice mode, no SMS sent. Your code is {{ session('dev_code') }}</p>@endif
