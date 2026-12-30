<?php

namespace App\Services;

use App\Models\Agent;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TokenEntry;
use App\Models\TokenPackage;
use App\Models\TokenPurchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** The only place that changes a token balance. Each change is written to token_entries in the same transaction. */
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

    /** A delivered order is charged once, however it came to be delivered. */
    public function charge(Order $order): void
    {
        if (TokenEntry::where('order_id', $order->id)->doesntExist()) {
            $cost = self::perOrder();
            $this->change($order->agent_id, -$cost, 'order', ['order_id' => $order->id]);
            $this->notices->tokenBalance(Agent::findOrFail($order->agent_id), $cost);
        }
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
            TokenPurchase::create(['agent_id' => $agent->id, 'tokens' => $package->tokens, 'price_cents' => $package->price_cents, 'receipt' => $receipt]);

            return true;
        });
    }

    /**
     * Adds the tokens of a payment that M-Pesa has confirmed. Safe to call any number of times.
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
            $this->change($purchase->agent_id, $purchase->tokens, 'purchase', ['token_purchase_id' => $purchase->id, 'note' => $receipt ?? 'M-Pesa prompt']);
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
                $this->change($purchase->agent_id, $purchase->tokens, 'purchase', ['token_purchase_id' => $purchase->id, 'user_id' => $by->id, 'note' => $purchase->receipt]);
            }
            AuditLog::record($approve ? 'tokens.approved' : 'tokens.rejected', $purchase, ['receipt' => $purchase->receipt, 'tokens' => $purchase->tokens]);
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
}
