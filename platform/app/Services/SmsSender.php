<?php

namespace App\Services;

use App\Models\SmsLog;
use App\Support\EnvFile;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/** Sends every text through Shanfix SMS. A developer's computer only writes to the log, unless a real test is asked for. */
class SmsSender
{
    /** The two Shanfix platforms. Keys and units belong to one or the other. */
    public const PLATFORMS = ['https://shanfixtechnology.com', 'https://sms.shanfixtechnology.com'];

    /** The balance that the last check saw. @var ?array{units: ?float, problem: ?string} */
    private ?array $checked = null;

    public function ready(): bool
    {
        return config('services.shanfix.url') && config('services.shanfix.client_id') && config('services.shanfix.key') && config('services.shanfix.sender');
    }

    /**
     * Uses these account details from now on, but only after Shanfix has accepted them. A wrong key would lock everybody out.
     *
     * @param  array{url: string, client_id: string, key: string, sender: string}  $account
     * @return string|null what went wrong
     */
    public function connect(array $account, ?string $testPhone = null): ?string
    {
        if (! is_writable(app()->environmentFilePath())) {
            return 'The site may not change its own .env file. Give your cPanel user write access to it.';
        }
        $problem = $this->check($account, $testPhone ? fn () => $this->send($testPhone, 'Bingwa Pap test message. Your SMS system is working.', 'test', real: true) : null);
        if (! $problem) {
            EnvFile::save(['SHANFIX_SMS_URL' => $account['url'], 'SHANFIX_SMS_CLIENT_ID' => $account['client_id'], 'SHANFIX_SMS_KEY' => $account['key'], 'SHANFIX_SMS_SENDER' => $account['sender']]);
            cache()->put('sms.balance', $this->checked, 60);
        }

        return $problem;
    }

    /**
     * Asks Shanfix about an account and sends the first message with it. When both work, this request goes on using it.
     *
     * @param  array{url: string, client_id: string, key: string, sender: string}  $account
     * @return string|null what went wrong
     */
    public function check(array $account, ?Closure $first = null): ?string
    {
        foreach (['client_id', 'key'] as $name) {
            if (! preg_match('/^[\w.\-]{4,200}$/D', $account[$name])) {
                return 'The client ID or key has characters that do not belong. Copy it again.';
            }
        }
        if (! preg_match('/^[A-Za-z0-9 _.&\-]{1,11}$/D', $account['sender'])) {
            return 'A sender ID has 1 to 11 letters or numbers.';
        }

        $old = config('services.shanfix');
        config(['services.shanfix' => $account + $old]);
        $balance = $this->balance();
        $problem = $balance['problem'];
        if (! $problem && $first) {
            try {
                $first();
            } catch (SmsFailed $e) {
                $problem = $e->getMessage();
            }
        }
        if ($problem) {
            config(['services.shanfix' => $old]);

            return 'Shanfix SMS said: '.rtrim($problem, '.').'.';
        }

        $this->checked = $balance;

        return null;
    }

    /** @param  'code'|'notice'|'receipt'|'test'  $kind */
    public function send(string $phone, string $message, string $kind = 'code', bool $real = false): void
    {
        if (! $real && (app()->environment('local') || (app()->environment('testing') && ! $this->ready()))) {
            Log::info('SMS (not really sent)', compact('phone', 'message'));
            SmsLog::create(['phone' => $phone, 'kind' => $kind, 'status' => 'practice']);

            return;
        }

        try {
            $id = $this->post($phone, $message, $kind);
        } catch (SmsFailed $e) {
            SmsLog::create(['phone' => $phone, 'kind' => $kind, 'status' => 'failed', 'reason' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e;
        }
        SmsLog::create(['phone' => $phone, 'kind' => $kind, 'status' => 'sent', 'provider_id' => $id]);
    }

    private function post(string $phone, string $message, string $kind): ?int
    {
        if (! $this->ready()) {
            throw new SmsFailed('Shanfix SMS is not set up yet.');
        }

        // Stops a flood from emptying the account. Codes have their own share, so nothing else can block signing in.
        if (! RateLimiter::attempt($kind === 'code' ? 'sms:codes' : 'sms:other', config('services.shanfix.daily_limit'), fn () => true, 86400)) {
            throw new SmsFailed('The daily SMS limit was reached.');
        }

        try {
            $response = $this->http()->post(config('services.shanfix.url').'/api/v1/sendsms.php', ['to' => $phone, 'sender_id' => config('services.shanfix.sender'), 'message' => $message]);
        } catch (ConnectionException $e) {
            throw new SmsFailed('Shanfix SMS could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful() || $response->json('success') !== true) {
            $why = $response->json('error');
            throw new SmsFailed(is_string($why) ? $why : "Shanfix SMS gave an unexpected answer (HTTP {$response->status()}).");
        }

        return is_numeric($response->json('message_id')) ? (int) $response->json('message_id') : null;
    }

    /** Units left in the account, or the reason we cannot tell. @return array{units: ?float, problem: ?string} */
    public function balance(): array
    {
        if (! $this->ready()) {
            return ['units' => null, 'problem' => 'Shanfix SMS is not set up yet.'];
        }

        try {
            $response = $this->http()->get(config('services.shanfix.url').'/api/v1/balance.php');
        } catch (ConnectionException) {
            return ['units' => null, 'problem' => 'Shanfix SMS could not be reached.'];
        }

        return $response->successful() && $response->json('success') === true && is_numeric($response->json('sms_units'))
            ? ['units' => (float) $response->json('sms_units'), 'problem' => null]
            : ['units' => null, 'problem' => is_string($response->json('error')) ? $response->json('error') : "Unexpected answer (HTTP {$response->status()})."];
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->acceptJson()->asJson()
            ->withHeaders(['X-Client-Id' => config('services.shanfix.client_id'), 'X-Api-Key' => config('services.shanfix.key')]);
    }
}
