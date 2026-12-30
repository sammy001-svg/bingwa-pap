<?php

namespace App\Services;

use App\Models\Agent;
use App\Support\EnvFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talks to Safaricom's Daraja API: shows an M-Pesa payment prompt on a phone, and asks how it ended.
 * It uses our own keys from .env, or after for() the keys of one shop. The two are never mixed.
 */
class MpesaPush
{
    /** The only codes that prove nothing was paid. Any other code is treated as "not known yet". */
    private const NOT_PAID = [
        1 => 'There was not enough money in the M-Pesa account.',
        1001 => 'The phone was busy with another M-Pesa payment. Try again in a minute.',
        1019 => 'The payment took too long. Try again.',
        1025 => 'M-Pesa could not show the prompt. Try again.',
        1032 => 'The payment was cancelled on the phone.',
        1037 => 'The phone did not answer. Check that it is on and has signal, then try again.',
        2001 => 'The M-Pesa PIN was wrong.',
        9999 => 'M-Pesa could not show the prompt. Try again.',
    ];

    /** What a key may look like. Anything else is a copying mistake, or could break the settings file. */
    public const KEY = '#^[A-Za-z0-9+/=_\-]{10,200}$#D';

    private ?array $own = null;

    private ?int $shop = null;

    /** The same calls with a shop's own keys. Without keys of its own a shop is simply not ready; ours are never used for it. */
    public function for(Agent $agent, ?array $keys = null): self
    {
        $copy = clone $this;
        $copy->shop = $agent->id;
        $account = $agent->mpesa;
        $copy->own = ($keys ?? ($account?->fits($agent) ? $account->keys() : null) ?? []) + ['type' => 'paybill', 'shortcode' => null, 'till' => null, 'key' => null, 'secret' => null, 'passkey' => null];

        return $copy;
    }

    private function keys(): array
    {
        return ($this->own ?? []) + config('services.mpesa');
    }

    public function ready(): bool
    {
        $c = $this->keys();

        return $c['key'] && $c['secret'] && $c['passkey'] && $c['shortcode'] && ($c['type'] === 'paybill' || $c['till']);
    }

    /** On a developer's computer without keys, payments are acted out. Never on the live site. */
    public function practice(): bool
    {
        return app()->environment('local') && ! $this->ready();
    }

    /**
     * Shows the prompt.
     *
     * @return array{state: 'sent'|'refused'|'unsure', id: ?string}
     */
    public function push(string $phone, int $shillings, string $account, string $callback, string $what = 'Tokens'): array
    {
        $c = $this->keys();
        $response = $this->call('/mpesa/stkpush/v1/processrequest', $this->signature() + [
            'TransactionType' => $c['type'] === 'till' ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline',
            'Amount' => $shillings,
            'PartyA' => $phone,
            'PartyB' => $c['type'] === 'till' ? $c['till'] : $c['shortcode'],
            'PhoneNumber' => $phone,
            'CallBackURL' => $callback,
            'AccountReference' => mb_substr($account, 0, 12),
            'TransactionDesc' => $what,
        ]);

        if ($response === false) {
            return ['state' => 'refused', 'id' => null];
        }
        if ($response?->json('ResponseCode') === '0' && is_string($id = $response->json('CheckoutRequestID')) && $id !== '' && strlen($id) <= 100) {
            cache()->forget($this->name('problem'));

            return ['state' => 'sent', 'id' => $id];
        }

        // Without a clear refusal the prompt may still be on its way, so the payment stays open.
        $refused = $response && ($response->clientError() || $response->json('errorCode') || $response->json('ResponseCode'));
        $this->problem($response ? 'HTTP '.$response->status().' '.($response->json('errorMessage') ?? $response->json('ResponseDescription') ?? '') : 'No answer from M-Pesa.');

        return ['state' => $refused ? 'refused' : 'unsure', 'id' => null];
    }

    /** @return array{state: 'paid'|'failed'|'waiting', reason: ?string} */
    public function status(string $checkoutId): array
    {
        $response = $this->call('/mpesa/stkpushquery/v1/query', $this->signature() + ['CheckoutRequestID' => $checkoutId]);
        if (! $response || ! $response->successful() || (string) $response->json('ResponseCode') !== '0' || $response->json('CheckoutRequestID') !== $checkoutId) {
            return ['state' => 'waiting', 'reason' => null];
        }

        return self::outcome($response->json('ResultCode'));
    }

    /** @return array{state: 'paid'|'failed'|'waiting', reason: ?string} */
    public static function outcome(mixed $code): array
    {
        if (! is_int($code) && ! (is_string($code) && ctype_digit($code))) {
            return ['state' => 'waiting', 'reason' => null];
        }

        return match (true) {
            (int) $code === 0 => ['state' => 'paid', 'reason' => null],
            isset(self::NOT_PAID[(int) $code]) => ['state' => 'failed', 'reason' => self::NOT_PAID[(int) $code]],
            default => ['state' => 'waiting', 'reason' => null],
        };
    }

    /**
     * Reads the code and the amount in cents from a message about a paid prompt.
     *
     * @return array{?string, ?int}
     */
    public static function paid(mixed $said): array
    {
        $items = collect(data_get($said, 'CallbackMetadata.Item'))->filter(fn ($i) => is_array($i) && isset($i['Name']))->pluck('Value', 'Name');
        $receipt = strtoupper((string) (is_scalar($items['MpesaReceiptNumber'] ?? null) ? $items['MpesaReceiptNumber'] : ''));

        return [preg_match('/^[A-Z0-9]{10}$/D', $receipt) ? $receipt : null, is_numeric($items['Amount'] ?? null) ? (int) round($items['Amount'] * 100) : null];
    }

    /** Proves the key and secret. Returns the problem, or null when they work. */
    public function test(): ?string
    {
        return $this->ready() ? $this->login() : 'M-Pesa prompts are not set up yet.';
    }

    /** Whether Safaricom accepts the consumer key and secret. It says nothing about the passkey. */
    public function login(): ?string
    {
        cache()->forget($this->tokenName());
        if (is_string($this->token())) {
            cache()->forget($this->name('problem'));

            return null;
        }

        return $this->lastProblem() ?? 'M-Pesa did not answer.';
    }

    public function lastProblem(): ?string
    {
        return cache($this->name('problem'));
    }

    /**
     * Checks our own keys and saves them in .env, so they are never in the database or its backups.
     *
     * @param  array{live: bool, type: string, shortcode: string, till: ?string, key: string, secret: string, passkey: string}  $keys
     */
    public function connect(array $keys): ?string
    {
        foreach (['shortcode', 'till'] as $name) {
            if (! preg_match('/^\d{5,8}$/D', (string) $keys[$name]) && ! ($name === 'till' && $keys['type'] === 'paybill')) {
                return 'The Paybill or Till number must be 5 to 8 digits.';
            }
        }
        foreach (['key', 'secret', 'passkey'] as $name) {
            if (! preg_match(self::KEY, (string) $keys[$name])) {
                return 'A key is too short or has characters that do not belong. Copy it again.';
            }
        }
        $before = config('services.mpesa');
        config(['services.mpesa' => $keys + $before]);
        if ($problem = $this->login()) {
            config(['services.mpesa' => $before]);

            return $problem;
        }

        EnvFile::save([
            'MPESA_ENV' => $keys['live'] ? 'live' : 'sandbox',
            'MPESA_TYPE' => $keys['type'],
            'MPESA_SHORTCODE' => $keys['shortcode'],
            'MPESA_TILL' => $keys['type'] === 'till' ? $keys['till'] : '',
            'MPESA_CONSUMER_KEY' => $keys['key'],
            'MPESA_CONSUMER_SECRET' => $keys['secret'],
            'MPESA_PASSKEY' => $keys['passkey'],
        ]);
        cache()->forget($this->name('test'));

        return null;
    }

    /** Safaricom refuses to send its messages to an address without https. */
    public static function reachable(): bool
    {
        return str_starts_with(self::home(), 'https://');
    }

    private static function home(): string
    {
        return rtrim((string) (config('services.mpesa.callback_base') ?: config('app.url')), '/');
    }

    /** Sends a real KES 1 prompt. Only that proves the number and the passkey belong together. */
    public function tryOut(string $phone): ?string
    {
        if (! self::reachable()) {
            return 'A test prompt only works on the live website, because Safaricom needs an https address.';
        }
        $answer = $this->push($phone, 1, 'TEST', self::home().'/api/pay/test', 'Test');
        if ($answer['state'] !== 'sent') {
            return 'The prompt was not sent. Safaricom said: '.($this->lastProblem() ?? 'nothing').' If the key and secret were accepted, check the passkey and the number.';
        }
        cache()->put($this->name('test'), ['id' => $answer['id'], 'phone' => $phone, 'state' => 'waiting', 'reason' => null, 'at' => now()->timestamp], 3600);

        return null;
    }

    /** How the last KES 1 test ended. @return array{id: string, phone: string, state: string, reason: ?string, at: int}|null */
    public function tried(bool $ask = false): ?array
    {
        $test = cache($this->name('test'));
        if (! $ask || ! $test || $test['state'] !== 'waiting' || $test['at'] > now()->timestamp - 10 || ! cache()->add($this->name('test.asked'), 1, 6)) {
            return $test;
        }
        $test = $this->status($test['id']) + $test;
        if ($test['state'] === 'waiting' && $test['at'] < now()->timestamp - 180) {
            $test = ['state' => 'failed', 'reason' => 'M-Pesa did not tell us how it ended. Try again.'] + $test;
        }
        cache()->put($this->name('test'), $test, 3600);

        return $test;
    }

    /** Clears what we remember about these keys. */
    public function forget(): void
    {
        foreach (['problem', 'test', 'test.asked'] as $what) {
            cache()->forget($this->name($what));
        }
    }

    private function name(string $what): string
    {
        return "mpesa.$what".($this->shop ? ".$this->shop" : '');
    }

    private function signature(): array
    {
        $c = $this->keys();
        $time = now('Africa/Nairobi')->format('YmdHis');

        return ['BusinessShortCode' => $c['shortcode'], 'Password' => base64_encode($c['shortcode'].$c['passkey'].$time), 'Timestamp' => $time];
    }

    /** Null means no answer, so anything may have happened. False means the request never left us. */
    private function call(string $path, array $body): Response|false|null
    {
        foreach ([1, 2] as $try) {
            if (! is_string($token = $this->token())) {
                return false;
            }
            try {
                $response = $this->http()->withToken($token)->post($path, $body);
            } catch (ConnectionException) {
                return null;
            }
            if ($response->status() !== 401) {
                return $response;
            }
            cache()->forget($this->tokenName()); // It ran out early; one fresh one is worth a try.
        }

        return $response;
    }

    private function token(): ?string
    {
        if (is_string($token = cache($this->tokenName()))) {
            return $token;
        }
        try {
            $response = $this->http()->withBasicAuth($this->keys()['key'], $this->keys()['secret'])->get('/oauth/v1/generate', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException) {
            $this->problem('M-Pesa could not be reached.');

            return null;
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            $this->problem("M-Pesa did not accept the consumer key and secret (HTTP {$response->status()}).");

            return null;
        }
        cache()->put($this->tokenName(), $token, max(60, (int) $response->json('expires_in') - 300));

        return $token;
    }

    /** Changing the keys must never reuse the old token. */
    private function tokenName(): string
    {
        $c = $this->keys();

        return 'mpesa.token.'.hash('sha256', $c['live'].$c['key'].$c['secret']);
    }

    private function http()
    {
        return Http::baseUrl(config('services.mpesa.live') ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke')
            ->connectTimeout(8)->timeout(20)->withoutRedirecting()->acceptJson()->asJson()->withUserAgent('BingwaPap/1.0');
    }

    /** Agents see a kind sentence; the real reason is kept for the control room and the log. */
    private function problem(string $why): void
    {
        $why = mb_substr(trim($why), 0, 200);
        Log::error('M-Pesa prompt'.($this->shop ? " of shop $this->shop" : '').': '.$why);
        cache()->put($this->name('problem'), $why, now()->addDay());
    }
}
