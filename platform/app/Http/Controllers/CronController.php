<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Support\CronJob;
use Illuminate\Support\Facades\Artisan;

class CronController extends Controller
{
    public function show()
    {
        return view('admin.cron', [
            'state' => CronJob::state(),
            'ranAt' => CronJob::ranAt(),
            'gap' => cache('schedule.gap'),
            'jobs' => collect(CronJob::JOBS)->map(fn ($job, $name) => [...$job, CronJob::last($name)]),
            'open' => Agent::where(['status' => 'approved', 'selling_on' => true])->count(),
        ]);
    }

    /** The same work as the command, for hosts that can only open a web address. */
    public function run(string $key)
    {
        abort_unless(hash_equals(CronJob::key(), $key), 404);
        // The host may hang up before the work is done.
        ignore_user_abort(true);
        rescue(fn () => set_time_limit(300), report: false);
        Artisan::call('schedule:run');

        return response("Done\n", 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}
