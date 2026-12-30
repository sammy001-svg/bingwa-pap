<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment for tokens, or for a plan of unlimited days. Method "code": the agent paid by hand and typed the M-Pesa code, and our team checks it.
 * Method "prompt": we asked M-Pesa to charge the agent's phone, and M-Pesa itself tells us the result.
 */
// Only ever written by TokenService and TokenCheckout, never from request input.
#[Unguarded]
class TokenPurchase extends Model
{
    protected $attributes = ['status' => 'pending', 'method' => 'code'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'checked_at' => 'datetime', 'days' => 'integer', 'ends_at' => 'datetime'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** Needs a person: a typed code, or a prompt that was paid but that M-Pesa has not confirmed for ten minutes. */
    public function scopeToCheck(Builder $query): void
    {
        $query->where('status', 'pending')->whereNotNull('receipt')
            ->where(fn ($q) => $q->where('method', 'code')->orWhere('created_at', '<', now()->subMinutes(10)));
    }

    /** What was paid for, such as "200 tokens" or "7 days of unlimited orders". */
    public function words(): string
    {
        return TokenPackage::words($this->tokens, $this->days);
    }

    /** The number on our receipt. */
    public function number(): string
    {
        return sprintf('BP-%06d', $this->id);
    }

    /** @return array{string, string} the pill colour and its words */
    public function pill(): array
    {
        return match (true) {
            $this->status === 'approved' => ['approved', $this->days ? 'Plan added' : 'Tokens added'],
            $this->status === 'pending' => ['pending', $this->method === 'prompt' ? 'Waiting for M-Pesa' : 'Being checked'],
            $this->status === 'failed' => ['rejected', 'Not paid'],
            default => ['rejected', $this->reason ? 'Closed' : 'Not found'],
        };
    }
}
