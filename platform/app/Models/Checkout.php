<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A customer paying on a shop's page with an M-Pesa prompt. */
// Only ever written by ShopCheckout, never from request input.
#[Unguarded]
class Checkout extends Model
{
    protected $attributes = ['status' => 'pending'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'paid_at' => 'datetime'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** What the customer should know now: waiting, unpaid, paid, sending, delivered, help or refunded. */
    public function stage(): string
    {
        return match (true) {
            $this->order !== null => match ($this->order->status) {
                OrderStatus::Queued, OrderStatus::Sending => 'sending',
                OrderStatus::Delivered => 'delivered',
                OrderStatus::Refunded => 'refunded',
                default => 'help',
            },
            $this->status === 'paid' => 'paid',
            $this->status === 'failed' => 'unpaid',
            default => 'waiting',
        };
    }

    /** @return array{string, string} the pill colour and its words, for the shop */
    public function pill(): array
    {
        return match ($this->status) {
            'paid' => ['approved', 'Paid'],
            'failed' => ['rejected', 'Not paid'],
            default => ['pending', 'Waiting'],
        };
    }
}
