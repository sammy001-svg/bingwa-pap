<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The only place that changes a token balance or the end of a plan. Each change is written to token_entries in the same transaction. */
class TokenService
{
    public function __construct(private Notices $notices) {}

    /** What one delivered order costs a shop. */
    public static function perOrder(): int
    {
        return max(1, (int) Setting::read('tokens_per_order'));
    }

    private function change(int $agentId, int $change, string $kind, array $extra = []): void
    {
        $agent = Agent::lockForUpdate()->findOrFail($agentId);
        $agent->forceFill(['tokens' => $agent->tokens + $change])->save();
        TokenEntry::create(['agent_id' => $agent->id, 'change' => $change, 'balance' => $agent->tokens, 'kind' => $kind] + $extra);
    }

    /** Moves the end of a plan. Days that were bought early are added after the running ones. The balance stays as it is. */
    private function extend(int $agentId, int $days, string $kind, string $note, array $extra = []): Carbon
    {
        $agent = Agent::lockForUpdate()->findOrFail($agentId);
        $until = ($agent->onPlan() ? $agent->unlimited_until->copy() : now())->addDays($days)->startOfSecond()->max(now()->startOfSecond());
        // Whoever loses days by our own hand gets no text about it.
        $agent->forceFill(['unlimited_until' => $until, 'plan_told' => $until->isFuture() ? 0 : 2])->save();
        TokenEntry::create(['agent_id' => $agent->id, 'change' => 0, 'balance' => $agent->tokens, 'kind' => $kind,
            'note' => $note.($until->isFuture() ? '. Unlimited until '.$agent->planEnds() : '. Unlimited use ended')] + $extra);

        return $until;
    }

    /** Hands over what was paid for. */
    private function deliver(TokenPurchase $purchase, array $extra = []): void
    {
        $extra += ['token_purchase_id' => $purchase->id];
        $note = $purchase->receipt ?? 'M-Pesa prompt';
        $purchase->days
            ? $purchase->update(['ends_at' => $this->extend($purchase->agent_id, $purchase->days, 'plan', $note, $extra)])
            : $this->change($purchase->agent_id, $purchase->tokens, 'purchase', $extra + ['note' => $note]);
    }

    /** A delivered order is charged once, however it came to be delivered. An order that began during a plan is free. */
    public function charge(Order $order): void
    {
        if (TokenEntry::where('order_id', $order->id)->doesntExist()) {
            $free = (bool) Agent::findOrFail($order->agent_id)->unlimited_until?->gt($order->claimed_at ?? now());
            $cost = $free ? 0 : self::perOrder();
            $this->change($order->agent_id, -$cost, 'order', ['order_id' => $order->id, 'note' => $free ? 'Unlimited plan' : null]);
            if ($cost) {
                $this->notices->tokenBalance(Agent::findOrFail($order->agent_id), $cost);
            }
        }
    }

    /** Every minute: one text shortly before a plan ends, and one when it has ended. */
    public function watchPlans(): void
    {
        Agent::with('user')->where('plan_told', '<', 2)->where('unlimited_until', '<=', now()->addHours(Agent::PLAN_SOON_HOURS))->get()->each(function (Agent $agent) {
            $ended = ! $agent->onPlan();
            // Bought again a moment ago: then this row no longer matches.
            $mine = Agent::whereKey($agent->id)->where('unlimited_until', $agent->unlimited_until)->where('plan_told', '<', $ended ? 2 : 1)->update(['plan_told' => $ended ? 2 : 1]);
            if ($mine && $agent->status === AgentStatus::Approved && $agent->unlimited_until->gt(now()->subDay())) {
                $this->notices->planEnding($agent, $ended);
            }
        });
    }

    /** Given once, the first time a shop is approved. */
    public function welcome(Agent $agent): void
    {
        $gift = (int) Setting::read('welcome_tokens');
        if ($gift > 0 && TokenEntry::where(['agent_id' => $agent->id, 'kind' => 'welcome'])->doesntExist()) {
            $this->change($agent->id, $gift, 'welcome');
        }
    }

    public function claim(Agent $agent, TokenPackage $package, string $receipt): bool
    {
        return DB::transaction(function () use ($agent, $package, $receipt) {
            Agent::lockForUpdate()->findOrFail($agent->id);
            $used = TokenPurchase::where('approved_receipt', $receipt)->exists()
                || TokenPurchase::where(['agent_id' => $agent->id, 'receipt' => $receipt, 'status' => 'pending'])->exists();
            if ($used) {
                return false;
            }
            TokenPurchase::create(['agent_id' => $agent->id, 'tokens' => $package->tokens, 'days' => $package->days, 'price_cents' => $package->price_cents, 'receipt' => $receipt]);

            return true;
        });
    }

    /**
     * Adds the tokens or days of a payment that M-Pesa has confirmed. Safe to call any number of times.
     * The callback, the waiting page and the every-minute check can all arrive here together.
     */
    public function credit(int $purchaseId, ?string $receipt = null): void
    {
        DB::transaction(function () use ($purchaseId, $receipt) {
            $purchase = TokenPurchase::lockForUpdate()->findOrFail($purchaseId);
            $receipt = $purchase->receipt ?? $receipt;
            if ($purchase->method !== 'prompt' || ! in_array($purchase->status, ['pending', 'failed', 'approved'], true)) {
                return;
            }
            $used = $receipt && TokenPurchase::where('approved_receipt', $receipt)->whereKeyNot($purchase->id)->lockForUpdate()->exists();

            if ($purchase->status === 'approved') {
                if ($used) {
                    Log::warning("Token payment $purchase->id was added twice: code $receipt was also approved by hand.");
                } elseif ($receipt && ! $purchase->approved_receipt) {
                    $purchase->update(['receipt' => $receipt, 'approved_receipt' => $receipt]);
                }

                return;
            }
            if ($used) {
                $purchase->update(['status' => 'rejected', 'reason' => 'Already added with its M-Pesa code.', 'reviewed_at' => now()]);

                return;
            }

            $purchase->update(['status' => 'approved', 'receipt' => $receipt, 'approved_receipt' => $receipt, 'reason' => null, 'reviewed_at' => now()]);
            if ($receipt) {
                // The agent may have typed the same code while waiting.
                TokenPurchase::where(['receipt' => $receipt, 'agent_id' => $purchase->agent_id, 'status' => 'pending'])->update(['status' => 'rejected', 'reason' => 'Already added by the M-Pesa prompt.', 'reviewed_at' => now()]);
            }
            $this->deliver($purchase);
            $this->notices->tokenPayment($purchase, true);
        }, 3);
    }

    /** Returns false when it was already decided, or the receipt has paid for something else. */
    public function review(int $purchaseId, bool $approve, User $by): bool
    {
        return DB::transaction(function () use ($purchaseId, $approve, $by) {
            $purchase = TokenPurchase::lockForUpdate()->findOrFail($purchaseId);
            if ($purchase->status !== 'pending' || ! $purchase->receipt || ($approve && TokenPurchase::where('approved_receipt', $purchase->receipt)->lockForUpdate()->exists())) {
                return false;
            }
            $purchase->update(['status' => $approve ? 'approved' : 'rejected', 'approved_receipt' => $approve ? $purchase->receipt : null, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
            if ($approve) {
                $this->deliver($purchase, ['user_id' => $by->id]);
            }
            AuditLog::record($approve ? 'tokens.approved' : 'tokens.rejected', $purchase, ['receipt' => $purchase->receipt, 'for' => $purchase->words()]);
            $this->notices->tokenPayment($purchase, $approve);

            return true;
        });
    }

    public function adjust(Agent $agent, int $change, string $note, User $by): void
    {
        DB::transaction(function () use ($agent, $change, $note, $by) {
            $this->change($agent->id, $change, 'adjust', ['user_id' => $by->id, 'note' => $note]);
            AuditLog::record('tokens.adjusted', $agent, ['change' => $change, 'note' => $note]);
        });
    }

    /** Gives or takes back unlimited days. Returns false when there is no running plan to shorten. */
    public function adjustDays(Agent $agent, int $days, string $note, User $by): bool
    {
        return DB::transaction(function () use ($agent, $days, $note, $by) {
            if ($days < 0 && ! Agent::lockForUpdate()->findOrFail($agent->id)->onPlan()) {
                return false;
            }
            $this->extend($agent->id, $days, 'adjust', $note, ['user_id' => $by->id]);
            AuditLog::record('tokens.adjusted', $agent, ['days' => $days, 'note' => $note]);

            return true;
        });
    }
}
