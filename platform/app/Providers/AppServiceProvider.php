<?php

namespace App\Providers;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Agent;
use App\Models\TokenPurchase;
use App\Support\CronJob;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Some hosts put another server in front that talks to us over plain http. Links must still say https.
        if (app()->isProduction() && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // So that the admin can see that each job really runs.
        Event::listen(ScheduledTaskFinished::class, fn ($e) => CronJob::finished($e->task->description, true));
        Event::listen(ScheduledTaskFailed::class, fn ($e) => CronJob::finished($e->task->description, false));

        // Nobody can guess these addresses, so each one counts for itself.
        RateLimiter::for('safaricom', fn (Request $request) => Limit::perMinute(600)->by($request->path()));
        RateLimiter::for('follow', fn (Request $request) => Limit::perMinute(90)->by($request->path()));

        // The counts shown beside the portal menu.
        View::composer('layouts.portal', function ($view) {
            $user = auth()->user();
            $view->with('badges', $user->role === Role::Agent
                ? ['agent.orders' => $user->agent->orders()->whereIn('status', OrderStatus::attention())->count()]
                : ['admin.agents' => Agent::where('status', 'pending')->count(), 'admin.tokens' => TokenPurchase::toCheck()->count()]);
        });
    }
}
