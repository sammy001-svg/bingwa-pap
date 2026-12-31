<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Bundle;
use App\Models\Checkout;
use App\Models\Device;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Support\MpesaMessage;
use App\Support\Phone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public const MAX_BUSY_TRIES = 5;

    /** A phone that has not answered in this time may or may not have sent the bundle. */
    public const STALE_MINUTES = 5;

    /** Older payments were probably already served by hand. */
    public const OLD_PAYMENT_MINUTES = 60;

    /** On a busy day the database can end one of two changes that wait for each other. That one simply starts again. */
    private const TRIES = 4;

    public function __construct(private TokenService $tokens, private Notices $notices) {}

    /** @return array{outcome: string, order: ?Order} */
    public function receive(Agent $agent, string $sender, string $text, ?Device $device = null): array
    {
        if (strtoupper(trim($sender)) !== 'MPESA') {
            return ['outcome' => 'ignored', 'order' => null];
        }

        if (MpesaMessage::isReversal($text)) {
            return $this->reverse($agent, MpesaMessage::codes($text));
        }

        if (! $message = MpesaMessage::parse($text)) {
            return ['outcome' => 'ignored', 'order' => null];
        }

        return $this->record($agent, $message, 'sms', $device);
    }

    /**
     * Saves a payment and opens its order. The same payment may arrive twice, from the phone and from Safaricom.
     *
     * @param  'sms'|'direct'|'prompt'|'unsure'  $source  "prompt" is a purchase on the shop's page, so $bundleId is what the customer chose
     * @return array{outcome: string, order: ?Order}
     */
    public function record(Agent $agent, MpesaMessage $message, string $source, ?Device $device = null, ?int $bundleId = null): array
    {
        // Our own token payments may come to the same Paybill. They must never become a bundle.
        if (preg_match('/^PAP\s*\d+$/i', (string) $message->account) && in_array($agent->pay_number, [Setting::read('company_pay_number'), config('services.mpesa.shortcode')], true)) {
            return ['outcome' => 'ignored', 'order' => null];
        }
        // The agent's own KES 1 test of the prompts.
        if ($message->cents === 100 && $message->account === 'TEST') {
            return ['outcome' => 'ignored', 'order' => null];
        }

        try {
            $known = false;
            $order = DB::transaction(function () use ($agent, $message, $source, $device, $bundleId, &$known) {
                $known = false;
                Agent::lockForUpdate()->findOrFail($agent->id);
                if ($order = $this->nameCode($agent, $message, $source)) {
                    $known = true;

                    return $order;
                }

                return $this->open($agent, $message, $source, $device, $bundleId);
            }, self::TRIES);
            if ($known) {
                return ['outcome' => 'duplicate', 'order' => $order];
            }
            // The phone makes a sound for payments it read itself. For the others only we can tell the agent.
            if ($source !== 'sms' && $order->status === OrderStatus::Choose) {
                $this->notices->orderWaiting($agent);
            }

            return ['outcome' => 'created', 'order' => $order];
        } catch (UniqueConstraintViolationException) {
            return ['outcome' => 'duplicate', 'order' => $this->complete($agent, $message, $source)];
        }
    }

    /**
     * A purchase on the shop's page that M-Pesa says was paid, while the M-Pesa code never reached us.
     * First looks for the same payment reported another way. $message carries a stand-in code.
     */
    public function recordWithoutCode(Agent $agent, MpesaMessage $message, int $bundleId, bool $create): ?Order
    {
        try {
            return DB::transaction(function () use ($agent, $message, $bundleId, $create) {
                Agent::lockForUpdate()->findOrFail($agent->id);
                $payment = Payment::where(['agent_id' => $agent->id, 'amount_cents' => $message->cents])->whereIn('source', ['sms', 'direct'])
                    ->where('created_at', '>=', $message->paidAt->copy()->subMinute())
                    ->whereNotIn('id', Order::whereIn('id', Checkout::where('agent_id', $agent->id)->whereNotNull('order_id')->select('order_id'))->select('payment_id'))
                    ->oldest('id')->get()->first(fn ($p) => $this->samePurchase($message, $p->payer_phone, $p->account));

                return $payment ? $payment->order : ($create ? $this->open($agent, $message, 'prompt', null, $bundleId) : null);
            }, self::TRIES);
        } catch (UniqueConstraintViolationException) {
            return Payment::where(['agent_id' => $agent->id, 'receipt' => $message->receipt])->first()?->order;
        }
    }

    /** Swaps a stand-in code for the real one when it turns up late. Otherwise one payment would become two orders. */
    private function nameCode(Agent $agent, MpesaMessage $message, string $source): ?Order
    {
        if ($source === 'unsure' || Payment::where(['agent_id' => $agent->id, 'receipt' => $message->receipt])->exists()) {
            return null;
        }
        $at = $message->paidAt ?? now();
        $payment = Payment::where(['agent_id' => $agent->id, 'amount_cents' => $message->cents])->where('receipt', 'like', 'STK-%')
            ->whereBetween('paid_at', [$at->copy()->subMinutes(5), $at->copy()->addMinutes(2)])->oldest('id')->lockForUpdate()->get()
            ->first(fn ($p) => $this->samePurchase($message, $p->payer_phone, $p->account));
        $payment?->update(['receipt' => $message->receipt, 'payer_name' => $message->payerName]);

        return $payment?->order;
    }

    private function samePurchase(MpesaMessage $message, ?string $payer, ?string $account): bool
    {
        // Safaricom may hide who paid, and a Till has no account number. What both reports do say must agree, and something must.
        $same = fn (?string $a, ?string $b) => $a && $b ? $a === $b : null;
        $checks = [$same($message->payerPhone, $payer), $same(Phone::normalize($message->account) ?? $message->account, Phone::normalize($account) ?? $account)];

        return in_array(true, $checks, true) && ! in_array(false, $checks, true);
    }

    private function open(Agent $agent, MpesaMessage $message, string $source, ?Device $device, ?int $bundleId): Order
    {
        $payment = Payment::create([
            'agent_id' => $agent->id,
            'device_id' => $device?->id,
            'receipt' => $message->receipt,
            'source' => $source,
            'amount_cents' => $message->cents,
            'payer_phone' => $message->payerPhone,
            'payer_name' => $message->payerName,
            'account' => $message->account,
            'paid_at' => $message->paidAt,
        ]);

        return Order::create(['agent_id' => $agent->id, 'payment_id' => $payment->id] + $this->decide($agent, $payment, $bundleId));
    }

    /** The second report of a payment can settle what the first left open: who paid, or whether it was real. */
    private function complete(Agent $agent, MpesaMessage $message, string $source): ?Order
    {
        return DB::transaction(function () use ($agent, $message, $source) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $payment = Payment::where(['agent_id' => $agent->id, 'receipt' => $message->receipt])->lockForUpdate()->firstOrFail();
            $order = Order::where('payment_id', $payment->id)->lockForUpdate()->first();
            $sure = $payment->source === 'unsure' && $source !== 'unsure';
            $phone = ! $payment->payer_phone && $message->payerPhone;
            $name = ! $payment->payer_name && $message->payerName;
            if ($source === 'unsure' || ! ($sure || $phone || $name) || $payment->amount_cents !== $message->cents) {
                return $order;
            }

            $payment->update(['source' => $sure ? $source : $payment->source, 'payer_phone' => $payment->payer_phone ?? $message->payerPhone, 'payer_name' => $payment->payer_name ?? $message->payerName]);
            if ($order?->status === OrderStatus::Choose && $order->attempt === 0 && ! $payment->reversed_at) {
                $order->update($this->decide($agent, $payment));
            }

            return $order;
        }, self::TRIES);
    }

    /** Which bundle, for whom, and whether it can go without asking the agent. */
    private function decide(Agent $agent, Payment $payment, ?int $bundleId = null): array
    {
        // A price may change while the customer types the PIN. What was chosen on the page is what was sold.
        $bundle = $bundleId ? Bundle::find($bundleId) : Offer::where(['agent_id' => $agent->id, 'price_cents' => $payment->amount_cents])->first()?->bundle;
        $forOther = Phone::normalize($payment->account);
        // A number-like account that is not valid is a typing mistake; guessing would send to the wrong person.
        $mistyped = ! $forOther && preg_match('/^[\d +\-]{7,}$/', (string) $payment->account) && $payment->account !== $agent->pay_number;
        $recipient = $mistyped ? null : ($forOther ?? $payment->payer_phone);

        $reason = match (true) {
            $payment->source === 'unsure' => 'We could not prove that Safaricom sent this payment. Find the code in your M-Pesa statement before you send.',
            $mistyped => "The customer typed $payment->account as the number to receive.",
            ! $recipient => 'M-Pesa did not show the full phone number. Ask the customer, then send.',
            ! $bundle => 'No offer costs this amount.',
            ! $bundle->is_active => 'This bundle is no longer available.',
            $payment->paid_at && $payment->paid_at->lt(now()->subMinutes(self::OLD_PAYMENT_MINUTES)) => 'This is an old payment. Check it was not already served.',
            default => null,
        };

        return ['bundle_id' => $bundle?->id, 'recipient' => $recipient, 'status' => $reason ? OrderStatus::Choose : OrderStatus::Queued, 'reason' => $reason];
    }

    private function reverse(Agent $agent, array $codes): array
    {
        return DB::transaction(function () use ($agent, $codes) {
            $payment = $agent->payments()->whereIn('receipt', $codes)->lockForUpdate()->first();
            if (! $payment) {
                return ['outcome' => 'ignored', 'order' => null];
            }

            $payment->update(['reversed_at' => $payment->reversed_at ?? now()]);
            $order = Order::where('payment_id', $payment->id)->lockForUpdate()->firstOrFail();
            if ($order->status === OrderStatus::Queued || $order->status->needsAgent()) {
                $order->update(['status' => OrderStatus::Cancelled, 'reason' => 'The payment was reversed.']);
            } elseif ($order->status !== OrderStatus::Cancelled) {
                $order->update(['reason' => 'The payment was reversed after sending started.']);
            }

            return ['outcome' => 'reversed', 'order' => $order];
        }, self::TRIES);
    }

    /** Hands a phone its next order. A phone never gets a second one before reporting the first. */
    public function claim(Device $device): ?Order
    {
        return DB::transaction(function () use ($device) {
            // Locking the shop first makes claims, stop switches and revocations take turns.
            $agent = Agent::lockForUpdate()->findOrFail($device->agent_id);
            $this->flagStale($agent);

            $open = Order::where(['device_id' => $device->id, 'status' => OrderStatus::Sending])->first();
            if ($open) {
                return $open;
            }

            // Orders already being sent will each use tokens, so they count against the balance.
            $inHand = $agent->orders()->where('status', OrderStatus::Sending)->count();
            if (! $agent->canSell() || ! $agent->covers($inHand + 1)) {
                return null;
            }

            $order = $agent->orders()->where('status', OrderStatus::Queued)
                ->where(fn ($q) => $q->whereNull('next_try_at')->orWhere('next_try_at', '<=', now()))
                ->oldest('id')->lockForUpdate()->first();

            if ($order && ! $order->bundle->menu_steps) {
                $order->update(['status' => OrderStatus::Failed, 'reason' => 'The menu steps for this bundle are not set up yet.']);

                return null;
            }

            $order?->update(['status' => OrderStatus::Sending, 'device_id' => $device->id, 'claimed_at' => now(), 'attempt' => $order->attempt + 1, 'reason' => null]);

            return $order;
        }, self::TRIES);
    }

    /** @param  'delivered'|'busy'|'failed'|'unknown'  $result */
    public function report(Device $device, int $orderId, int $attempt, string $result, ?string $reason = null): ?Order
    {
        return DB::transaction(function () use ($device, $orderId, $attempt, $result, $reason) {
            // Same lock order as claim(), so the two can never deadlock.
            $agent = Agent::lockForUpdate()->findOrFail($device->agent_id);
            $order = Order::where(['device_id' => $device->id, 'attempt' => $attempt])->lockForUpdate()->find($orderId);
            $late = $order?->status === OrderStatus::Check;

            // Only the current attempt can be reported, and a late "delivered" or "failed" may settle a doubt.
            if (! $order || ! ($order->status === OrderStatus::Sending || ($late && in_array($result, ['delivered', 'failed'], true)))) {
                return null;
            }

            $tries = $order->busy_tries + 1;
            $retry = $result === 'busy' && $tries < self::MAX_BUSY_TRIES && ! $order->payment->reversed_at;
            // Every later order would fail the same way, so the shop waits. Nothing was sold, so this one can safely go again,
            // but only once: an order that keeps failing must not hold up the others.
            $empty = $result === 'failed' && ! $order->payment->reversed_at && preg_match('/insufficient|not enough/i', (string) $reason);
            $order->update(match (true) {
                $empty && $order->busy_tries < self::MAX_BUSY_TRIES - 1 => ['status' => OrderStatus::Queued, 'busy_tries' => self::MAX_BUSY_TRIES - 1, 'next_try_at' => null, 'reason' => 'Your Bingwa line needs more airtime. Top it up, then switch selling on.'],
                $result === 'delivered' => ['status' => OrderStatus::Delivered, 'delivered_at' => now(), 'reason' => null],
                $retry => ['status' => OrderStatus::Queued, 'busy_tries' => $tries, 'next_try_at' => now()->addSeconds(15 * 2 ** ($tries - 1)), 'reason' => 'The network was busy. Trying again.'],
                $result === 'busy' => ['status' => OrderStatus::Failed, 'busy_tries' => $tries, 'reason' => $reason ? "Tried $tries times. $reason" : 'The network stayed busy.'],
                $result === 'failed' => ['status' => OrderStatus::Failed, 'reason' => $reason ?: 'Safaricom did not accept this bundle.'],
                default => ['status' => OrderStatus::Check, 'reason' => $reason ?: 'The phone could not tell if the bundle was sent.'],
            });
            if ($empty && $agent->selling_on) {
                $agent->forceFill(['selling_on' => false])->save();
                $this->notices->lineEmpty($agent);
            }
            if ($order->status === OrderStatus::Delivered) {
                $this->tokens->charge($order);
            }

            return $order;
        }, self::TRIES);
    }

    public function flagStale(?Agent $agent = null): int
    {
        $stuck = fn () => Order::where('status', OrderStatus::Sending)->where('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES));
        // Looked up first and changed one by one, so that this never holds up the orders of other shops.
        $ids = $stuck()->when($agent, fn ($q) => $q->where('agent_id', $agent->id))->pluck('id');

        return $ids->isEmpty() ? 0 : $stuck()->whereKey($ids)
            ->update(['status' => OrderStatus::Check, 'reason' => 'The phone stopped answering while sending. Check before sending again.']);
    }

    /** An agent settling an order by hand. Returns false when the order has moved on. */
    public function settle(Agent $agent, int $orderId, string $action, ?int $offerId = null, ?string $recipient = null): bool
    {
        return DB::transaction(function () use ($agent, $orderId, $action, $offerId, $recipient) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $order = $agent->orders()->with('payment')->lockForUpdate()->findOrFail($orderId);
            if (! $order->status->needsAgent()) {
                return false;
            }

            if ($action === 'send') {
                $bundle = $offerId ? $agent->offers()->findOrFail($offerId)->bundle_id : $order->bundle_id;
                $to = $recipient ?? $order->recipient;
                if (! $bundle || ! $to || $order->payment->reversed_at) {
                    return false;
                }
                $order->update(['status' => OrderStatus::Queued, 'bundle_id' => $bundle, 'recipient' => $to, 'reason' => null, 'busy_tries' => 0, 'next_try_at' => null]);
            } elseif ($action === 'arrived' && $order->status === OrderStatus::Check) {
                $order->update(['status' => OrderStatus::Delivered, 'delivered_at' => now(), 'reason' => 'Confirmed by the agent.']);
                $this->tokens->charge($order);
            } elseif ($action === 'refunded') {
                $order->update(['status' => OrderStatus::Refunded, 'reason' => 'The agent returned the money.']);
            } else {
                return false;
            }

            AuditLog::record("order.$action", $order, ['receipt' => $order->payment->receipt]);

            return true;
        });
    }
}
