<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\Bundle;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupService;
use App\Services\MpesaPush;
use App\Services\Onfon;
use App\Services\SmsSender;
use App\Support\CronJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class Check extends Command
{
    protected $signature = 'bingwa:check';

    protected $description = 'Check that this site is safe and ready to go live';

    private int $wrong = 0;

    public function handle(BackupService $backups, SmsSender $sms, MpesaPush $mpesa): int
    {
        $newest = $backups->files()[0] ?? null;

        $this->line('Must be right:');
        $this->must(app()->isProduction(), 'APP_ENV is production', 'Set APP_ENV=production. Any other value shows sign-in codes on the page.');
        $this->must(! config('app.debug'), 'Error details are hidden', 'Set APP_DEBUG=false.');
        $this->must(str_starts_with((string) config('app.url'), 'https://'), 'The address uses https', 'Set APP_URL to https://your-domain.');
        $this->must((bool) config('session.secure'), 'Cookies are only sent over https', 'Set SESSION_SECURE_COOKIE=true.');
        $balance = $sms->balance();
        $this->must($balance['problem'] === null, 'Onfon Media SMS is connected', $balance['problem'].' Run: php artisan bingwa:sms-setup');
        $this->must($balance['credit'] === null || $balance['credit'] >= 1, 'The SMS account has credit', 'Top up the Onfon account. Nobody can receive a sign-in code without credit.');
        $this->must(is_writable(storage_path('framework/views')) && is_writable(storage_path('logs')), 'The storage folder can be written to', 'Give your cPanel user write access to storage.');
        $this->must(User::where('phone', 'like', '2547005551%')->doesntExist(), 'No practice accounts', 'Practice accounts with a known password are in this database. Start with a new, empty database.');
        $this->must(User::where(['role' => Role::Admin, 'is_active' => true])->exists(), 'There is an admin', 'Run: php artisan bingwa:staff 07XXXXXXXX "Full Name" admin');
        $this->must(CronJob::state() === 'on', 'The cron job runs every minute', 'Sign in as admin, open Cron job and follow the steps, then wait two minutes.');
        $this->must(DB::table('agents')->whereRaw('tokens <> (select coalesce(sum(`change`), 0) from token_entries where agent_id = agents.id)')->doesntExist(), 'Token balances match their history', 'A balance was changed outside the site. Stop and investigate.');

        $this->line('Before selling:');
        $this->should($balance['credit'] >= Onfon::LOW, 'At least KES '.Onfon::LOW.' of SMS credit left', 'Top up the Onfon account soon.');
        $this->should($newest && filemtime($newest) > now()->subHours(26)->timestamp, 'There is a backup from the last day', 'Run: php artisan bingwa:backup');
        $this->should((bool) Setting::read('company_pay_number'), 'Your Paybill for token sales is set', 'Set it in the control room, under Tokens.');
        $problem = $mpesa->test();
        $this->should($problem === null, 'Agents can buy tokens with an M-Pesa prompt', $problem.' Set it in the control room, under M-Pesa.');
        $this->should($problem !== null || config('services.mpesa.live'), 'M-Pesa uses live keys', 'These are sandbox keys, so no real money moves.');
        $this->should((bool) Setting::read('support_whatsapp'), 'The website shows your WhatsApp number', 'Set it in the control room, under Website.');
        $this->should(Bundle::where('is_active', true)->whereNotNull('menu_steps')->exists(), 'At least one bundle has menu steps', 'Add them in the control room, under Bundles.');

        $this->newLine();
        $this->wrong ? $this->error("$this->wrong to fix before going live.") : $this->info('Ready.');

        return $this->wrong ? self::FAILURE : self::SUCCESS;
    }

    private function must(bool $ok, string $good, string $fix): void
    {
        $this->wrong += $ok ? 0 : 1;
        $this->line($ok ? "  <info>OK</info>    $good" : "  <error>FIX</error>   $fix");
    }

    private function should(bool $ok, string $good, string $fix): void
    {
        $this->line($ok ? "  <info>OK</info>    $good" : "  <comment>LATER</comment> $fix");
    }
}
