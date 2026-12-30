<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Unguarded]
class TokenEntry extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Token entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Token entries cannot be deleted.'));
    }

    /** The change as it is shown. Days and free orders move no tokens. */
    public function amount(): string
    {
        return match (true) {
            (bool) $this->change => ($this->change > 0 ? '+' : '').number_format($this->change),
            $this->kind === 'order' => 'Free',
            default => 'Days',
        };
    }

    public function label(): string
    {
        return ['welcome' => 'Welcome gift', 'purchase' => 'Tokens bought', 'plan' => 'Unlimited plan bought', 'order' => 'Order delivered', 'adjust' => 'Changed by our team'][$this->kind];
    }
}
