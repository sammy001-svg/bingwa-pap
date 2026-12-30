<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One line of our price list: a number of tokens, or a plan with a number of days on which orders use no tokens. */
#[Fillable(['name', 'tokens', 'days', 'price_cents', 'is_active'])]
class TokenPackage extends Model
{
    protected $attributes = ['tokens' => 0];

    /** A first price list, so that nobody has to start with an empty page: tokens, days, KES. */
    public const EXAMPLES = [[0, 1, 30], [0, 3, 80], [0, 7, 200], [0, 30, 500], [100, null, 15], [600, null, 60], [1500, null, 140]];

    /** Any number of tokens at the single-token price, in whole shillings because M-Pesa takes no cents. */
    public static function custom(int $tokens, int $centsEach): self
    {
        return new self(['tokens' => $tokens, 'price_cents' => (int) ceil($tokens * $centsEach / 100) * 100]);
    }

    /** What somebody gets, in words for the middle of a sentence. */
    public static function words(int $tokens, ?int $days): string
    {
        return $days ? $days.' '.Str::plural('day', $days).' of unlimited orders' : number_format($tokens).' '.Str::plural('token', $tokens);
    }

    /** Plans first, short ones before long ones, and then the tokens. */
    public function scopeListed(Builder $query): void
    {
        $query->orderByRaw('days is null')->orderBy('days')->orderBy('tokens')->orderBy('price_cents')->orderBy('id');
    }

    public function isPlan(): bool
    {
        return (bool) $this->days;
    }

    public function title(): string
    {
        return $this->name ?: match (true) {
            ! $this->days => self::words($this->tokens, null),
            $this->days === 1 => 'Daily plan',
            $this->days === 7 => '1 week plan',
            in_array($this->days, [30, 31], true) => '1 month plan',
            default => "$this->days day plan",
        };
    }

    /** The small line below the title. */
    public function detail(int $perOrder): string
    {
        if ($this->days) {
            return 'Unlimited orders for '.($this->days === 1 ? '24 hours' : "$this->days days");
        }
        $orders = intdiv($this->tokens, $perOrder);

        return $this->name && $perOrder === 1 ? self::words($this->tokens, null).', no expiry'
            : ($this->name ? self::words($this->tokens, null).', enough' : 'Enough').' for '.number_format($orders).' '.Str::plural('order', $orders).', no expiry';
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'tokens' => 'integer', 'days' => 'integer', 'price_cents' => 'integer'];
    }
}
