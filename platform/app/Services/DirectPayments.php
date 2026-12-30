<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Support\Money;
use App\Support\MpesaMessage;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;

/** Customer payments that Safaricom sends to the website itself (Daraja "C2B"), so no phone has to read them. Paybill only. */
class DirectPayments
{
    public function __construct(private OrderService $orders) {}

    /**
     * Tells Safaricom where to send this Paybill's payments, with the shop's own keys.
     * Returns what went wrong, or null.
     */
    public function connect(Agent $agent, string $key, string $secret): ?string
    {
        $url = $this->url($agent);
        if (! str_starts_with($url, 'https://')) {
            return 'This only works on the live website, because Safaricom needs an https address.';
        }

        $http = fn () => Http::baseUrl(config('services.mpesa.live') ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke')
            ->connectTimeout(8)->timeout(20)->withoutRedirecting()->acceptJson()->asJson()->withUserAgent('BingwaPap/1.0');
        try {
            $token = $http()->withBasicAuth($key, $secret)->get('/oauth/v1/generate', ['grant_type' => 'client_credentials'])->json('access_token');
            if (! is_string($token) || $token === '') {
                return 'Safaricom did not accept the consumer key and secret. Copy them again from your live app.';
            }
            $answer = $http()->withToken($token)->post('/mpesa/c2b/v2/registerurl', [
                'ShortCode' => $agent->pay_number,
                // "Completed": if our site is ever down, the customer can still pay.
                'ResponseType' => 'Completed',
                'ConfirmationURL' => $url,
                'ValidationURL' => "$url/check",
            ]);
        } catch (ConnectionException) {
            return 'Safaricom did not answer. Pay a small amount to your Paybill. If it does not appear under Orders in two minutes, try again.';
        }

        if (! $answer->successful() || (string) $answer->json('ResponseCode') !== '0') {
            $why = mb_substr((string) (is_string($answer->json('errorMessage')) ? $answer->json('errorMessage') : $answer->json('ResponseDescription')), 0, 200);
            Log::error("Direct payments for shop $agent->id: HTTP {$answer->status()} $why");

            return stripos($why, 'already registered') !== false
                ? 'This Paybill already sends its payments to another system. Delete the old address in the Daraja portal, under Self Services, URL Management, then try again.'
                : 'Safaricom said: '.($why ?: "HTTP {$answer->status()}");
        }

        $agent->forceFill(['direct_number' => $agent->pay_number, 'direct_at' => now()])->save();
        AuditLog::record('shop.direct', $agent, ['paybill' => $agent->pay_number]);

        return null;
    }

    /** It must never change after connecting: a live Paybill can be registered only once. */
    public function url(Agent $agent): string
    {
        return rtrim(config('services.mpesa.callback_base') ?: config('app.url'), '/')."/api/paid/$agent->id/".$this->key($agent->id);
    }

    public function key(int $agentId): string
    {
        return substr(hash_hmac('sha256', "shop-payment:$agentId", config('app.key')), 0, 40);
    }

    /** One payment. Anything we cannot be sure about waits for the agent; it is never thrown away. */
    public function hear(Agent $agent, array $body, string $ip): void
    {
        $text = fn (string $name) => is_scalar($body[$name] ?? null) && strtolower((string) $body[$name]) !== 'null' ? trim((string) $body[$name]) : '';
        $receipt = strtoupper($text('TransID'));
        if (! preg_match('/^[A-Z0-9]{10}$/D', $receipt) || ! preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $text('TransAmount')) || (float) $text('TransAmount') <= 0) {
            Log::error("Direct payment for shop $agent->id could not be read.");

            return;
        }

        $name = trim(preg_replace('/\s+/', ' ', $text('FirstName').' '.$text('MiddleName').' '.$text('LastName')));
        $message = new MpesaMessage(
            $receipt,
            Money::cents($text('TransAmount')),
            Phone::normalize($text('MSISDN')), // Safaricom hides part of it, which gives null.
            $name !== '' ? mb_substr($name, 0, 100) : null,
            $text('BillRefNumber') !== '' ? mb_substr($text('BillRefNumber'), 0, 50) : null,
            $this->time($text('TransTime')),
        );

        $known = IpUtils::checkIp($ip, config('services.mpesa.ips')) && $text('BusinessShortCode') === ($agent->direct_number ?? $agent->pay_number);
        if (! $known) {
            Log::warning("Direct payment $receipt for shop $agent->id came from $ip for {$text('BusinessShortCode')}, so the agent must check it.");
        }
        if ($known && ! $agent->direct_at) {
            // Safaricom had connected us, but its answer never reached us.
            $agent->forceFill(['direct_number' => $agent->pay_number, 'direct_at' => now()])->save();
        }
        $this->orders->record($agent, $message, $known ? 'direct' : 'unsure');
    }

    private function time(string $time): ?Carbon
    {
        return preg_match('/^20\d{12}$/D', $time) ? rescue(fn () => Carbon::createFromFormat('YmdHis', $time, 'Africa/Nairobi')->utc(), null, false) : null;
    }
}
