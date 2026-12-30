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

    public function label(): string
    {
        return ['welcome' => 'Welcome gift', 'purchase' => 'Tokens bought', 'order' => 'Order delivered', 'adjust' => 'Changed by our team'][$this->kind];
    }
}
