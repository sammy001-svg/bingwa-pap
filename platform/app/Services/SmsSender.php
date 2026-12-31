<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\SmsAccount;
use App\Models\SmsLog;
use App\Support\EnvFile;
use App\Support\Phone;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/** Sends every text, through our Onfon account or a shop's own. A developer's computer only writes to the log, unless a real test is asked for. */
class SmsSender
{
    /** After this many calls without an answer in a minute, texts that can be missed no longer wait for the service. */
    private const AWAY = 5;

    private const TEST = 'Bingwa Pap test message. Your SMS system is working.';

    public function ready(): bool
    {
        return $this->ours()->ready();
    }

    /**
     * Uses these account details from now on, but only after a real message was accepted. A wrong key would lock everybody out.
     *
     * @param  array{client_id: string, key: string, access_key: string, sender: string}  $account
     * @return string|null what went wrong
     */
    public function connect(array $account, string $testPhone): ?string
    {
        if (! is_writable(app()->environmentFilePath())) {
            return 'The site may not change its own .env file. Give your cPanel user write access to it.';
        }
        $problem = $this->check($account, fn () => $this->test($testPhone));
        if (! $problem) {
            EnvFile::save(['ONFON_SMS_CLIENT_ID' => $account['client_id'], 'ONFON_SMS_API_KEY' => $account['key'], 'ONFON_SMS_ACCESS_KEY' => $account['access_key'], 'ONFON_SMS_SENDER' => $account['sender']]);
        }

        return $problem;
    }

    /**
     * Sends the first message with an account. When Onfon accepts it, this request goes on using that account.
     *
     * @param  array{client_id: string, key: string, access_key: string, sender: string}  $account
     * @return string|null what went wrong
     */
    public function check(array $account, Closure $first): ?string
    {
        if ($flaw = (new Onfon($account))->flaw()) {
            return $flaw;
        }

        $old = config('services.onfon');
        config(['services.onfon' => $account + $old]);
        try {
            $first();
        } catch (SmsFailed $e) {
            config(['services.onfon' => $old]);

            return $e->getMessage();
        }

        return null;
    }

    public function test(string $phone, ?SmsAccount $shop = null): void
    {
        try {
            $this->send($phone, self::TEST, 'test', real: true, shop: $shop);
        } finally {
            cache()->forget(self::balanceKey($shop));
        }
    }

    /** @param  'code'|'notice'|'receipt'|'test'  $kind */
    public function send(string $phone, string $message, string $kind = 'code', bool $real = false, ?SmsAccount $shop = null): void
    {
        $phone = Phone::normalize($phone) ?? $phone;
        $log = ['phone' => $phone, 'kind' => $kind, 'agent_id' => $shop?->agent_id];
        if (! $real && (app()->environment('local') || (app()->environment('testing') && ! $shop && ! $this->ready()))) {
            Log::info('SMS (not really sent)', compact('phone', 'message'));
            SmsLog::create($log + ['status' => 'practice']);

            return;
        }

        try {
            // Each call that waits for an answer keeps a place on the server busy, and payments need those places too.
            if (in_array($kind, ['notice', 'receipt'], true) && RateLimiter::tooManyAttempts('sms:away', self::AWAY)) {
                throw new SmsFailed('The SMS service was not answering.');
            }
            $id = $shop ? $shop->onfon()->send($phone, $message) : $this->post($phone, $message, $kind);
        } catch (SmsFailed $e) {
            if ($e instanceof SmsDelayed) {
                RateLimiter::hit('sms:away', 60);
            }
            SmsLog::create($log + ['status' => 'failed', 'reason' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e;
        }
        SmsLog::create($log + ['status' => 'sent', 'provider_id' => $id]);
    }

    private function post(string $phone, string $message, string $kind): ?string
    {
        // Stops a flood from emptying our account. Codes have their own share, so nothing else can block signing in.
        // A shop needs no limit: it sends one receipt for each bundle that somebody paid for.
        if ($this->ready() && ! RateLimiter::attempt($kind === 'code' ? 'sms:codes' : 'sms:other', self::limit(), fn () => true, 86400)) {
            throw new SmsFailed('The daily SMS limit was reached. The admin can raise it under SMS.');
        }

        return $this->ours()->send($phone, $message, repeat: $kind === 'code');
    }

    /** Codes may use this many a day, and all other texts the same again. */
    public static function limit(): int
    {
        return (int) (Setting::read('sms_daily_limit') ?? config('services.onfon.daily_limit'));
    }

    /** How much of that is used, in percent, by whichever of the two is fuller. */
    public static function used(): int
    {
        return (int) round(100 * max(RateLimiter::attempts('sms:codes'), RateLimiter::attempts('sms:other')) / max(1, self::limit()));
    }

    /** Asks Onfon at most once a minute. @return array{credit: ?float, problem: ?string} */
    public function balance(?SmsAccount $shop = null): array
    {
        return cache()->remember(self::balanceKey($shop), 60, fn () => ($shop?->onfon() ?? $this->ours())->balance());
    }

    private static function balanceKey(?SmsAccount $shop): string
    {
        return 'sms.credit'.($shop ? ".$shop->agent_id" : '');
    }

    private function ours(): Onfon
    {
        return new Onfon(config('services.onfon'));
    }
}
