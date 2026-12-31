<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** The one line that cPanel runs every minute, and what we know about its last runs. */
class CronJob
{
    public const JOBS = [
        'finish-token-payments' => ['Token payments from agents', 'Adds the tokens or plan, even if the agent closed the page', 'Every minute'],
        'finish-shop-payments' => ['Payments on shop pages', 'Makes the order, even if the customer closed the page', 'Every minute'],
        'flag-stale-orders' => ['Orders a phone never finished', 'Asks the agent to check them, so nothing is sent twice', 'Every minute'],
        'watch-phones' => ['Selling phones that went silent', 'Texts the agent once', 'Every minute'],
        'watch-plans' => ['Unlimited plans that end', 'Texts the agent before the end and at the end', 'Every minute'],
        'daily-tokens' => ['Tokens for the day', 'Generated each morning, if switched on in Tokens', 'Every minute'],
        'backup' => ['Database backup', 'The newest 14 are kept', 'Daily, 02:30'],
        'old-codes' => ['Used sign-in codes', 'Removed after a day', 'Daily, 03:00'],
        'old-sms-logs' => ['Old SMS records', 'Removed after 90 days', 'Daily, 03:10'],
    ];

    /** Called at the start of every run. */
    public static function beat(): void
    {
        $last = cache('schedule.ran_at');
        cache()->forever('schedule.gap', $last ? now()->timestamp - $last : null);
        cache()->forever('schedule.ran_at', now()->timestamp);
    }

    public static function finished(?string $job, bool $ok): void
    {
        if (isset(self::JOBS[$job])) {
            cache()->forever("schedule.job.$job", ['at' => now()->timestamp, 'ok' => $ok]);
        }
    }

    /** @return ?array{at: Carbon, ok: bool} */
    public static function last(string $job): ?array
    {
        $run = cache("schedule.job.$job");

        return $run ? ['at' => Carbon::createFromTimestamp($run['at'], 'Africa/Nairobi'), 'ok' => $run['ok']] : null;
    }

    public static function ranAt(): ?Carbon
    {
        return ($at = cache('schedule.ran_at')) ? Carbon::createFromTimestamp($at, 'Africa/Nairobi') : null;
    }

    /** @return 'on'|'slow'|'off' Slow means it runs, but not every minute. */
    public static function state(): string
    {
        $at = cache('schedule.ran_at');
        $age = $at ? now()->timestamp - $at : null;

        return match (true) {
            $age === null || $age > 1800 => 'off',
            $age > 180 || cache('schedule.gap') > 150 => 'slow',
            default => 'on',
        };
    }

    /** False on a practice computer, where the real folders are not known yet. */
    public static function knowsPaths(): bool
    {
        return PHP_OS_FAMILY !== 'Windows';
    }

    public static function command(): string
    {
        [$folder, $php] = self::knowsPaths() ? [base_path(), PHP_BINDIR.'/php'] : ['/home/USER/bingwapap', '/opt/cpanel/ea-php'.PHP_MAJOR_VERSION.PHP_MINOR_VERSION.'/root/usr/bin/php'];
        $quote = fn (string $path) => preg_match('~^[\w./-]+$~', $path) ? $path : escapeshellarg($path);

        return "cd {$quote($folder)} && {$quote($php)} artisan schedule:run >/dev/null 2>&1";
    }

    /** For hosts that cannot run the command. It only does work that is due anyway. */
    public static function webCommand(): string
    {
        return 'curl -fsS -m 300 "'.rtrim(config('app.url'), '/').'/api/cron/'.self::key().'" >/dev/null 2>&1';
    }

    public static function key(): string
    {
        return substr(hash_hmac('sha256', 'cron', config('app.key')), 0, 40);
    }
}
