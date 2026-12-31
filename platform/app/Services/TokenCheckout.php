<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Agents paying for tokens or a plan with an M-Pesa prompt. They are added only after M-Pesa itself, asked by us,
 * says the payment went through. What arrives at the callback address is a hint, never proof.
 */
class TokenCheckout
{
    public function __construct(private MpesaPush $mpesa, private TokenService $tokens) {}

    public function available(): bool
    {
        return $this->mpesa->ready() || $this->mpesa->practice();
    }

    /** Returns what went wrong, or null when the agent should now look at the phone. */
    public function start(Agent $agent, TokenPackage $package, string $phone): ?string
    {
        // Two quick taps, or two open tabs, must not make two prompts.
        $lock = cache()->lock("token-prompt:$agent->id", 60);
        if (! $lock->get()) {
            return 'A payment is already starting. Look at your phone.';
        }

        try {
            if (TokenPurchase::where(['agent_id' => $agent->id, 'method' => 'prompt', 'status' => 'pending'])->where('created_at', '>', now()->subSeconds(90))->exists()) {
                return 'A payment is already waiting on your phone. Finish it, or wait a minute and try again.';
            }
            // Stops anybody using us to bother a stranger with prompts.
            if (! RateLimiter::attempt("token-prompt-to:$phone", 6, fn () => true, 1800)) {
                return 'That number has had too many prompts. Try again in 30 minutes, or pay by hand.';
            }

            $purchase = TokenPurchase::create(['agent_id' => $agent->id, 'tokens' => $package->tokens, 'days' => $package->days, 'price_cents' => $package->price_cents, 'method' => 'prompt', 'phone' => $phone]);
            $answer = $this->mpesa->practice()
                ? ['state' => 'sent', 'id' => "PRACTICE-$purchase->id"]
                : $this->mpesa->push($phone, intdiv($package->price_cents, 100), "PAP$agent->id", $this->callbackUrl($purchase));

            if ($answer['state'] === 'refused') {
                $this->fail($purchase, 'M-Pesa could not show the prompt.');

                return 'M-Pesa could not show the prompt just now. No money was taken. Try again, or pay by hand.';
            }
            if ($answer['id']) {
                // The callback can be faster than this answer, and may have saved the same number already.
                TokenPurchase::whereKey($purchase->id)->whereNull('checkout_id')->update(['checkout_id' => $answer['id']]);
            }

            return null;
        } finally {
            $lock->release();
        }
    }

    public function callbackUrl(TokenPurchase $purchase): string
    {
        return rtrim(config('services.mpesa.callback_base') ?: config('app.url'), '/')."/api/pay/$purchase->id/".$this->key($purchase->id);
    }

    /** Only Safaricom is ever given this address, and it cannot be worked out from another one. */
    public function key(int $id): string
    {
        return substr(hash_hmac('sha256', "token-payment:$id", config('app.key')), 0, 40);
    }

    /** What M-Pesa sends when the agent has answered the prompt. */
    public function hear(TokenPurchase $purchase, array $body): void
    {
        $said = data_get($body, 'Body.stkCallback');
        $id = data_get($said, 'CheckoutRequestID');
        if (! is_string($id) || $id === '' || strlen($id) > 100 || ($purchase->checkout_id && $purchase->checkout_id !== $id)) {
            return;
        }

        $outcome = MpesaPush::outcome(data_get($said, 'ResultCode'));
        if ($outcome['state'] === 'failed') {
            $this->fail($purchase, $outcome['reason']);

            return;
        }
        if ($outcome['state'] !== 'paid') {
            return;
        }

        [$receipt, $paid] = MpesaPush::paid($said);
        if (! $receipt || $paid !== $purchase->price_cents) {
            Log::error("Token payment $purchase->id: the M-Pesa message did not match the price or had no code.");

            return;
        }

        if ($purchase->status === 'approved') {
            $this->tokens->credit($purchase->id, $receipt); // Already added; this only fills in the code.

            return;
        }
        try {
            // A payment we had given up on opens again.
            TokenPurchase::whereKey($purchase->id)->whereIn('status', ['pending', 'failed'])
                ->update(['status' => 'pending', 'reason' => null, 'receipt' => $receipt, 'checkout_id' => $id]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $this->check($purchase->fresh(), true);
    }

    /** Asks M-Pesa how the payment ended, at most once every eight seconds. */
    public function check(TokenPurchase $purchase, bool $now = false): void
    {
        if ($purchase->method !== 'prompt' || $purchase->status !== 'pending' || ! $purchase->checkout_id) {
            return;
        }
        $mine = TokenPurchase::whereKey($purchase->id)->where('status', 'pending')
            ->when(! $now, fn ($q) => $q->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subSeconds(8))))
            ->update(['checked_at' => now()]);
        if (! $mine && ! $now) {
            return;
        }

        if ($this->mpesa->practice()) {
            $this->act($purchase);

            return;
        }
        $answer = $this->mpesa->status($purchase->checkout_id);
        if ($answer['state'] === 'paid') {
            $this->tokens->credit($purchase->id);
        } elseif ($answer['state'] === 'failed' && ! $purchase->receipt) {
            $this->fail($purchase, $answer['reason']);
        }
    }

    /** Every minute: finishes payments whose callback never came, even when the agent has closed the page. */
    public function sweep(): void
    {
        $open = fn () => TokenPurchase::where(['method' => 'prompt', 'status' => 'pending']);
        $open()->whereNull('receipt')->where(fn ($q) => $q
            ->where('created_at', '<', now()->subDay())
            ->orWhere(fn ($q) => $q->whereNull('checkout_id')->where('created_at', '<', now()->subMinutes(10))))
            ->get()->each(fn ($p) => $this->fail($p, 'M-Pesa never confirmed this payment. If money left your account, send us the M-Pesa code.'));

        $stop = microtime(true) + 40;
        $open()->whereNotNull('checkout_id')->where('created_at', '<', now()->subSeconds(20))
            ->where(fn ($q) => $q->where('created_at', '>', now()->subMinutes(10))->orWhereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(15)))
            ->orderBy('checked_at')->limit(20)->get()
            ->each(function ($purchase) use ($stop) {
                rescue(fn () => $this->check($purchase));

                return microtime(true) < $stop;
            });
    }

    private function fail(TokenPurchase $purchase, string $reason): void
    {
        TokenPurchase::whereKey($purchase->id)->where('status', 'pending')->whereNull('receipt')->update(['status' => 'failed', 'reason' => $reason]);
    }

    private function act(TokenPurchase $purchase): void
    {
        if ($purchase->created_at->gt(now()->subSeconds(6))) {
            return;
        }
        str_ends_with($purchase->phone, '000')
            ? $this->fail($purchase, MpesaPush::outcome(1032)['reason'])
            : $this->tokens->credit($purchase->id, 'P'.strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)).'7');
    }
}
