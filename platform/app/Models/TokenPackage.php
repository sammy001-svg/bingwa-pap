<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['tokens', 'price_cents', 'is_active'])]
class TokenPackage extends Model
{
    /** Any number of tokens at the single-token price, in whole shillings because M-Pesa takes no cents. */
    public static function custom(int $tokens, int $centsEach): self
    {
        return new self(['tokens' => $tokens, 'price_cents' => (int) ceil($tokens * $centsEach / 100) * 100]);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
