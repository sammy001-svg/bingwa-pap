<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Only ever written by OrderService, never from request input.
#[Unguarded]
class Payment extends Model
{
    protected function casts(): array
    {
        return ['paid_at' => 'datetime', 'reversed_at' => 'datetime'];
    }

    /** The M-Pesa code, or null while we only have our stand-in for it. */
    public function code(): ?string
    {
        return str_starts_with($this->receipt, 'STK-') ? null : $this->receipt;
    }

    public function order(): HasOne
    {
        return $this->hasOne(Order::class);
    }
}
