<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\TokenBatch;
use App\Models\TokenEntry;
use App\Models\TokenPurchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The tokens we have made and not yet handed out. It decides what may be offered for sale.
 * It never holds back tokens that somebody has already paid for, so the stock can go below zero.
 */
class TokenStock
{
    /** Null while no tokens were ever generated: then there is no limit. */
    public function left(): ?int
    {
        $first = TokenBatch::oldest('id')->first();

        return $first ? (int) TokenBatch::sum('tokens') - (int) TokenEntry::where('id', '>', $first->after_entry)->where('kind', '!=', 'order')->sum('change') : null;
    }

    /** What can be offered now. Payments still waiting for a PIN are already spoken for. */
    public function open(): ?int
    {
        $left = $this->left();

        return $left === null ? null : max(0, $left - (int) TokenPurchase::where(['method' => 'prompt', 'status' => 'pending'])->where('created_at', '>', now()->subMinutes(10))->sum('tokens'));
    }

    /** A minus number takes back tokens that were not sold. Returns false when there are not that many. */
    public function generate(int $tokens, User $by): bool
    {
        return DB::transaction(function () use ($tokens, $by) {
            // Two people pressing the button together take turns.
            Setting::whereKey('token_target')->lockForUpdate()->first();
            if ($tokens < 0 && $this->left() + $tokens < 0) {
                return false;
            }
            $batch = $this->add($tokens, ['user_id' => $by->id]);
            AuditLog::record('tokens.generated', $batch, ['tokens' => $tokens]);

            return true;
        });
    }

    /** Once a day, fills the stock up to the daily target. Runs every minute, so a missed midnight does no harm. */
    public function morning(): void
    {
        $target = (int) Setting::read('token_target');
        $today = now('Africa/Nairobi')->toDateString();
        if (Setting::read('token_auto') !== '1' || $target < 1 || TokenBatch::where('auto_day', $today)->exists()) {
            return;
        }
        $this->add(max(0, $target - max(0, (int) $this->left())), ['auto_day' => $today]);
    }

    private function add(int $tokens, array $extra): TokenBatch
    {
        return TokenBatch::create(['tokens' => $tokens, 'after_entry' => (int) TokenEntry::max('id')] + $extra);
    }
}
