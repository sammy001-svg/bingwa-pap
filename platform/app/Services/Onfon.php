<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** One Onfon Media SMS account: ours, or a shop's own. Nothing is ever sent twice, because a text that timed out may still arrive. */
class Onfon
{
    /** Below this many shillings we ask for a top-up. */
    public const LOW = 100;

    private const URL = 'https://api.onfonmedia.co.ke/v1/sms';

    /** Onfon's codes that the owner of the account can do something about. */
    private const REASONS = [
        7 => 'Onfon does not accept this client ID, API key or access key.',
        10 => 'Onfon does not accept this client ID, API key or access key.',
        401 => 'Onfon does not accept this client ID, API key or access key.',
        13 => 'Onfon does not accept this phone number.',
        15 => 'Onfon has not approved this sender ID for the account.',
        21 => 'The Onfon account has no credit left. Top it up.',
    ];

    /** @param  array{client_id?: ?string, key?: ?string, access_key?: ?string, sender?: ?string}  $account */
    public function __construct(private array $account) {}

    public function ready(): bool
    {
        return ! empty($this->account['client_id']) && ! empty($this->account['key']) && ! empty($this->account['sender']);
    }

    /** What is wrong with the details themselves. These signs would break the settings file or the request. */
    public function flaw(): ?string
    {
        foreach (['client_id', 'key', 'access_key'] as $name) {
            $value = (string) ($this->account[$name] ?? '');
            if (! preg_match('/^[^"\'\\\\$`\x00-\x1F\x7F-\xFF]{2,200}$/D', $value) && ($name !== 'access_key' || $value !== '')) {
                return 'The '.['client_id' => 'client ID', 'key' => 'API key', 'access_key' => 'access key'][$name].' has signs that do not belong there. Copy it again.';
            }
        }

        return preg_match('/^[A-Za-z0-9 _.&\-]{1,11}$/D', (string) ($this->account['sender'] ?? '')) ? null : 'A sender ID has 1 to 11 letters or numbers.';
    }

    /** @return string|null Onfon's own number for the message */
    public function send(string $phone, string $text): ?string
    {
        if (! $this->ready()) {
            throw new SmsFailed('Onfon Media is not set up yet.');
        }

        try {
            $response = $this->http()->asJson()->post(self::URL.'/SendBulkSMS', [
                'SenderId' => $this->account['sender'],
                // Other alphabets and signs would arrive as question marks.
                'IsUnicode' => ! mb_check_encoding($text, 'ASCII'),
                'IsFlash' => false,
                'MessageParameters' => [['Number' => $phone, 'Text' => $text]],
                'ApiKey' => $this->account['key'],
                'ClientId' => $this->account['client_id'],
            ]);
        } catch (ConnectionException $e) {
            throw new SmsFailed('Onfon could not be reached. Try again in a few minutes.', previous: $e);
        }
        if ($problem = $this->problem($response)) {
            throw $problem === self::REASONS[13] ? new NumberRefused($problem) : new SmsFailed($problem);
        }
        $id = $response->json('Data.0.MessageId');

        return is_scalar($id) && $id !== '' ? mb_substr((string) $id, 0, 100) : null;
    }

    /** Money left in the account, in shillings, or the reason we cannot tell. @return array{credit: ?float, problem: ?string} */
    public function balance(): array
    {
        if (! $this->ready()) {
            return ['credit' => null, 'problem' => 'Onfon Media is not set up yet.'];
        }

        try {
            $response = $this->http()->get(self::URL.'/Balance', ['ApiKey' => $this->account['key'], 'ClientId' => $this->account['client_id']]);
        } catch (ConnectionException) {
            // The words of this error hold the whole address, and with it the key.
            return ['credit' => null, 'problem' => 'Onfon could not be reached.'];
        }
        if ($problem = $this->problem($response)) {
            return ['credit' => null, 'problem' => $problem];
        }

        $plans = array_filter((array) $response->json('Data'), 'is_array');
        $plan = array_find($plans, fn ($p) => str_contains(strtoupper((string) json_encode($p['PluginType'] ?? '')), 'SMS')) ?? current($plans);
        $credit = $plan['Credits'] ?? null;

        return ['credit' => is_scalar($credit) && preg_match('/-?\d[\d,]*(\.\d+)?/', (string) $credit, $found) ? (float) str_replace(',', '', $found[0]) : null, 'problem' => null];
    }

    /** Onfon reports most problems inside its answer: once for the whole request and once for the message. */
    private function problem(Response $response): ?string
    {
        $said = [
            [$response->json('Data.0.MessageErrorCode'), $response->json('Data.0.MessageErrorDescription')],
            [$response->json('ErrorCode'), $response->json('ErrorDescription')],
        ];
        // Codes come as 0, "0" and "000".
        $codes = array_map(fn ($one) => is_numeric($one[0]) ? (int) $one[0] : null, $said);
        if ($response->successful() && $codes[1] === 0 && ! $codes[0]) {
            return null;
        }

        foreach ($codes as $code) {
            if (isset(self::REASONS[$code])) {
                return self::REASONS[$code];
            }
        }
        foreach ($said as [, $words]) {
            if (is_string($words) && preg_match('/invalid\W+(mobile|phone|msisdn|number|recipient|destination)/i', $words)) {
                return self::REASONS[13];
            }
            if (is_string($words) && ! in_array(strtolower(trim($words)), ['', 'null', 'success'], true)) {
                return 'Onfon said: '.rtrim(mb_substr(trim($words), 0, 150), '.').'.';
            }
        }

        return "Onfon gave an unexpected answer (HTTP {$response->status()}).";
    }

    private function http(): PendingRequest
    {
        return Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->acceptJson()
            // Accounts without an access key of their own use the API key here.
            ->withHeaders(['AccessKey' => ($this->account['access_key'] ?? null) ?: $this->account['key']]);
    }
}
