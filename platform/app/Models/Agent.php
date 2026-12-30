<?php

namespace App\Models;

use App\Enums\AgentStatus;
use App\Services\TokenService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

#[Fillable(['shop_name', 'town', 'pay_type', 'pay_number', 'contact_phone', 'slogan'])]
class Agent extends Model
{
    protected $attributes = ['status' => 'pending', 'pay_type' => 'paybill', 'selling_on' => false];

    protected function casts(): array
    {
        return ['status' => AgentStatus::class, 'reviewed_at' => 'datetime', 'selling_on' => 'boolean', 'direct_at' => 'datetime'];
    }

    public function canSell(): bool
    {
        return $this->status === AgentStatus::Approved && $this->selling_on && $this->user->is_active;
    }

    /** What still stops this shop from selling, in the order to fix it. @return list<string> */
    public function setupLeft(): array
    {
        return array_keys(array_filter([
            'Add your Paybill or Till number' => ! $this->pay_number,
            'Set a price for at least one bundle' => $this->offers()->doesntExist(),
            'Pair your selling phone' => $this->devices()->whereNotNull('token_hash')->whereNull('revoked_at')->doesntExist(),
        ]));
    }

    /** Prices customers can pay right now. */
    public function onSale(): Collection
    {
        return $this->offers()->with('bundle')->whereHas('bundle', fn ($q) => $q->where('is_active', true))->orderBy('price_cents')->get();
    }

    /** Safaricom reports payments to the current number straight to us. */
    public function hasDirectPayments(): bool
    {
        return $this->direct_at && $this->pay_type === 'paybill' && $this->direct_number === $this->pay_number;
    }

    /** Low enough to warn, high enough to still have time to buy. */
    public function lowOnTokens(): bool
    {
        return $this->tokens < 10 * TokenService::perOrder();
    }

    public function orderCost(): int
    {
        return TokenService::perOrder();
    }

    /** Can pay for one more delivery. */
    public function hasTokens(): bool
    {
        return $this->tokens >= TokenService::perOrder();
    }

    /** The shop's public page. */
    public function posterUrl(bool $absolute = true): string
    {
        return route('shop', [$this->id, Str::slug($this->shop_name) ?: 'shop'], $absolute);
    }

    /** Shops whose page is open to everybody. */
    public function scopeFindable(Builder $query): void
    {
        $query->where('status', AgentStatus::Approved)->whereNotNull('pay_number')->whereHas('user', fn ($user) => $user->where('is_active', true));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The shop's own Daraja keys, if it has saved any. */
    public function mpesa(): HasOne
    {
        return $this->hasOne(MpesaAccount::class);
    }

    /** The shop's own Onfon account for receipts, if it has connected one. */
    public function sms(): HasOne
    {
        return $this->hasOne(SmsAccount::class);
    }

    public function checkouts(): HasMany
    {
        return $this->hasMany(Checkout::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(Offer::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
