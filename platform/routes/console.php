<?php

use App\Models\OtpCode;
use App\Models\SmsLog;
use App\Services\BackupService;
use App\Services\OrderService;
use App\Services\PhoneWatch;
use App\Services\ShopCheckout;
use App\Services\TokenCheckout;
use App\Services\TokenService;
use App\Services\TokenStock;
use App\Services\Updater;
use App\Support\CronJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Plain calls instead of commands, because many shared hosts do not let PHP start other programs.
// First of all, because the jobs below expect the new database. Usually a visitor was faster; see FinishUpdate.
Schedule::call(fn (Updater $updater) => $updater->run(patience: 240))->everyMinute()->when(fn () => Updater::waiting())->name('update-database');

Schedule::call(function (OrderService $orders) {
    CronJob::beat();
    $orders->flagStale();
})->everyMinute()->name('flag-stale-orders');

Schedule::call(fn (TokenCheckout $checkout) => $checkout->sweep())->everyMinute()->name('finish-token-payments');

Schedule::call(fn (ShopCheckout $checkout) => $checkout->sweep())->everyMinute()->name('finish-shop-payments');

Schedule::call(fn (PhoneWatch $watch) => $watch->run())->everyMinute()->name('watch-phones');

Schedule::call(fn (TokenService $tokens) => $tokens->watchPlans())->everyMinute()->name('watch-plans');

Schedule::call(fn (TokenStock $stock) => $stock->morning())->everyMinute()->name('daily-tokens');

// Reading saved copies of the settings and addresses is faster. They are gone after an update; see bootstrap/preflight.php.
Schedule::call(fn () => Artisan::call('optimize'))->everyMinute()->when(fn () => app()->isProduction() && ! app()->routesAreCached())->name('finish-update');

Schedule::call(fn (BackupService $backups) => $backups->run())->dailyAt('02:30')->timezone('Africa/Nairobi')->name('backup');
Schedule::call(function () {
    OtpCode::where('expires_at', '<', now()->subDay())->delete();
    // Counters of phone numbers and addresses that never came back. Nothing else removes them.
    foreach (['cache', 'cache_locks'] as $table) {
        DB::table($table)->where('expiration', '<', now()->subDay()->timestamp)->delete();
    }
})->dailyAt('03:00')->timezone('Africa/Nairobi')->name('old-codes');
Schedule::call(function () {
    // In small steps, so that new texts can be saved in between.
    while (SmsLog::where('created_at', '<', now()->subDays(90))->limit(2000)->delete() === 2000) {
    }
})->dailyAt('03:10')->timezone('Africa/Nairobi')->name('old-sms-logs');
