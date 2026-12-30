<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Agent;
use App\Models\Checkout;
use App\Models\Offer;
use App\Support\MpesaMessage;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Customers buying on a shop's page with an M-Pesa prompt. The money goes straight to the agent's own Paybill or Till.
 *
 * The same payment can also reach us from the agent's phone and from the Paybill itself. All three carry the same
 * M-Pesa code, so OrderService makes one order out of them, whichever comes first.
 */
class ShopCheckout
{
    /** A phone that is on asks for work every few seconds. */
    private const PHONE_MINUTES = 10;

    /** How long we wait for the M-Pesa code of a payment that M-Pesa has already confirmed. */
    private const CODE_MINUTES = 2;

    public function __construct(private MpesaPush $mpesa, private OrderService $orders) {}

    public function available(Agent $agent): bool
    {
        $mpesa = $this->mpesa->for($agent);

        return $mpesa->ready() || $mpesa->practice();
    }

    /** Nobody should be asked for money that the shop cannot serve soon. */
    public function open(Agent $agent): bool
    {
        $waiting = $agent->orders()->whereIn('status', [OrderStatus::Queued, OrderStatus::Sending])->count();

        return $agent->canSell() && $agent->tokens >= ($waiting + 1) * $agent->orderCost()
            && (app()->environment('local') || $agent->devices()->able()->where('last_seen_at', '>', now()->subMinutes(self::PHONE_MINUTES))->exists());
    }

    /** Returns the checkout to follow, or what went wrong. */
    public function start(Agent $agent, Offer $offer, string $recipient, string $payer): Checkout|string
    {
        if (! $this->open($agent)) {
            return 'This shop is not sending bundles right now. No money was taken. Try again later.';
        }
        // A Till does not tell us who the bundle is for, so it always goes to the number that pays.
        if ($agent->pay_type === 'till') {
            $recipient = $payer;
        }
        if ($offer->bundle->once_daily && $agent->orders()->where(['recipient' => $recipient, 'bundle_id' => $offer->bundle_id])
            ->whereIn('status', [OrderStatus::Queued, OrderStatus::Sending, OrderStatus::Delivered])->where('created_at', '>=', now('Africa/Nairobi')->startOfDay()->utc())->exists()) {
            return 'That number already has this bundle today, and Safaricom allows it once a day. Choose another one.';
        }

        // Two quick taps, or two open tabs, must not make two prompts.
        $lock = cache()->lock("shop-prompt:$payer", 60);
        if (! $lock->get()) {
            return 'A payment is already starting. Look at your phone.';
        }

        try {
            if (Checkout::where(['payer' => $payer, 'status' => 'pending'])->where('created_at', '>', now()->subSeconds(90))->exists()) {
                return 'A payment is already waiting on that phone. Finish it, or wait a minute and try again.';
            }
            // Stops anybody using a shop to bother a stranger with prompts. Paying clears the count.
            if (! RateLimiter::attempt("shop-prompt-to:$payer", 5, fn () => true, 1800)) {
                return 'That number has had too many prompts. Try again in 30 minutes.';
            }

            $checkout = Checkout::create(['agent_id' => $agent->id, 'bundle_id' => $offer->bundle_id, 'token' => Str::random(40), 'amount_cents' => $offer->price_cents, 'payer' => $payer, 'recipient' => $recipient]);
            $mpesa = $this->mpesa->for($agent);
            $answer = $mpesa->practice()
                ? ['state' => 'sent', 'id' => "PRACTICE-SHOP-$checkout->id"]
                : $mpesa->push($payer, intdiv($offer->price_cents, 100), $this->account($checkout), $this->callbackUrl($checkout), 'Bundles');

            if ($answer['state'] === 'refused') {
                $this->fail($checkout, 'M-Pesa could not show the prompt.');

                return "M-Pesa could not show the prompt just now. No money was taken. Try again, or pay $agent->pay_number by hand.";
            }
            if ($answer['id']) {
                // The callback can be faster than this answer, and may have saved the same number already.
                Checkout::whereKey($checkout->id)->whereNull('checkout_id')->update(['checkout_id' => $answer['id']]);
            }

            return $checkout;
        } finally {
            $lock->release();
        }
    }

    public function callbackUrl(Checkout $checkout): string
    {
        return rtrim(config('services.mpesa.callback_base') ?: config('app.url'), '/')."/api/buy/$checkout->id/".$this->key($checkout->id);
    }

    /** Only Safaricom is ever given this address, and it cannot be worked out from another one. */
    public function key(int $id): string
    {
        return substr(hash_hmac('sha256', "shop-checkout:$id", config('app.key')), 0, 40);
    }

    /** What M-Pesa sends when the customer has answered the prompt. */
    public function hear(Checkout $checkout, array $body, string $ip): void
    {
        $said = data_get($body, 'Body.stkCallback');
        $id = data_get($said, 'CheckoutRequestID');
        if (! is_string($id) || $id === '' || strlen($id) > 100 || ($checkout->checkout_id && $checkout->checkout_id !== $id) || $checkout->receipt) {
            return;
        }

        $outcome = MpesaPush::outcome(data_get($said, 'ResultCode'));
        if ($outcome['state'] === 'failed') {
            $this->fail($checkout, $outcome['reason']);

            return;
        }
        if ($outcome['state'] !== 'paid') {
            return;
        }

        [$receipt, $cents] = MpesaPush::paid($said);
        if (! $receipt || $cents !== $checkout->amount_cents) {
            Log::error("Shop payment $checkout->id: the M-Pesa message did not match the price or had no code.");

            return;
        }

        try {
            Checkout::whereKey($checkout->id)->whereNull('receipt')->update(['receipt' => $receipt, 'checkout_id' => $id]);
            // A payment we had given up on opens again.
            Checkout::whereKey($checkout->id)->where('status', 'failed')->update(['status' => 'pending', 'reason' => null]);
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $checkout->refresh();

        // It came to a secret address from Safaricom itself. From anywhere else it is only a hint, so we ask.
        $checkout->status === 'paid' || IpUtils::checkIp($ip, config('services.mpesa.ips'))
            ? $this->paid($checkout)
            : $this->check($checkout, true);
    }

    /** Asks M-Pesa how the payment ended, at most once every eight seconds. */
    public function check(Checkout $checkout, bool $now = false): void
    {
        if ($checkout->status === 'paid' && ! $checkout->order_id) {
            $this->finish($checkout);
        }
        if ($checkout->status !== 'pending' || ! $checkout->checkout_id) {
            return;
        }
        $mine = Checkout::whereKey($checkout->id)->where('status', 'pending')
            ->when(! $now, fn ($q) => $q->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', now()->subSeconds(8))))
            ->update(['checked_at' => now()]);
        if (! $mine && ! $now) {
            return;
        }

        $mpesa = $this->mpesa->for($checkout->agent);
        if ($mpesa->practice()) {
            $this->act($checkout);

            return;
        }
        if (! $mpesa->ready()) {
            return; // The shop removed its keys while this was open.
        }
        $answer = $mpesa->status($checkout->checkout_id);
        if ($answer['state'] === 'paid') {
            $this->paid($checkout);
        } elseif ($answer['state'] === 'failed') {
            $this->fail($checkout, $answer['reason']);
        }
    }

    /** Every minute: finishes payments whose callback never came, even when the customer has closed the page. */
    public function sweep(): void
    {
        $open = fn () => Checkout::with('agent')->where('status', 'pending');
        $open()->whereNull('receipt')->where(fn ($q) => $q
            ->where('created_at', '<', now()->subDay())
            ->orWhere(fn ($q) => $q->whereNull('checkout_id')->where('created_at', '<', now()->subMinutes(10))))
            ->get()->each(fn ($c) => $this->fail($c, 'M-Pesa never confirmed this payment. If money left your account, call the shop with your M-Pesa code.'));

        // We were told it was paid, but M-Pesa does not answer our question. The agent decides.
        $open()->whereNotNull('receipt')->where('updated_at', '<', now()->subMinutes(5))->get()
            ->each(fn ($c) => rescue(fn () => $this->finish($c, 'unsure')));

        Checkout::with('agent')->where('status', 'paid')->whereNull('order_id')->limit(100)->get()->each(fn ($c) => rescue(fn () => $this->finish($c)));

        $stop = microtime(true) + 25;
        $open()->whereNotNull('checkout_id')->where('created_at', '<', now()->subSeconds(20))
            ->where(fn ($q) => $q->where('created_at', '>', now()->subMinutes(10))->orWhereNull('checked_at')->orWhere('checked_at', '<', now()->subMinutes(15)))
            ->orderBy('checked_at')->limit(40)->get()
            ->each(function ($checkout) use ($stop) {
                rescue(fn () => $this->check($checkout));

                return microtime(true) < $stop;
            });
    }

    private function paid(Checkout $checkout): void
    {
        Checkout::whereKey($checkout->id)->where('status', '!=', 'paid')->update(['status' => 'paid', 'reason' => null, 'paid_at' => now()]);
        RateLimiter::clear("shop-prompt-to:$checkout->payer");
        $this->finish($checkout->refresh());
    }

    /** Turns the payment into its order. */
    private function finish(Checkout $checkout, string $source = 'prompt'): void
    {
        $order = $checkout->receipt
            ? $this->orders->record($checkout->agent, $this->message($checkout, $checkout->receipt), $source, bundleId: $checkout->bundle_id)['order']
            : $this->orders->recordWithoutCode($checkout->agent, $this->message($checkout, 'STK-'.strtoupper(base_convert((string) $checkout->id, 10, 36))), $checkout->bundle_id, $checkout->paid_at->lt(now()->subMinutes(self::CODE_MINUTES)));
        if ($order) {
            Checkout::whereKey($checkout->id)->update(['order_id' => $order->id, 'status' => 'paid', 'paid_at' => $checkout->paid_at ?? now()]);
        }
        $checkout->refresh();
    }

    private function message(Checkout $checkout, string $receipt): MpesaMessage
    {
        return new MpesaMessage($receipt, $checkout->amount_cents, $checkout->payer, null, $checkout->agent->pay_type === 'paybill' ? $this->account($checkout) : null, $checkout->created_at);
    }

    /** With a Paybill the account number says who gets the bundle, exactly as when a customer pays by hand. */
    private function account(Checkout $checkout): string
    {
        return str_replace(' ', '', Phone::display($checkout->recipient));
    }

    private function fail(Checkout $checkout, string $reason): void
    {
        Checkout::whereKey($checkout->id)->where('status', 'pending')->whereNull('receipt')->update(['status' => 'failed', 'reason' => $reason]);
    }

    private function act(Checkout $checkout): void
    {
        if ($checkout->created_at->gt(now()->subSeconds(6))) {
            return;
        }
        if (str_ends_with($checkout->payer, '000')) {
            $this->fail($checkout, MpesaPush::outcome(1032)['reason']);

            return;
        }
        Checkout::whereKey($checkout->id)->update(['receipt' => 'P'.strtoupper(substr(bin2hex(random_bytes(5)), 0, 8)).'7']);
        $this->paid($checkout->refresh());
    }
}
