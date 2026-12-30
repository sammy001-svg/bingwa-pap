<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['name'])]
#[Hidden(['token_hash', 'pair_hash'])]
class Device extends Model
{
    /** What the app says when it cannot sell: a short name, why, and what to do on the phone. */
    public const TROUBLES = [
        'locked' => ['Locked', 'it is locked', 'Remove its screen lock, then open Pap Seller.'],
        'helper' => ['Menu helper off', 'its menu helper is off', 'Open Pap Seller and switch it on.'],
        'access' => ['No SMS access', 'it has no SMS and phone access', 'Open Pap Seller and allow it.'],
        'line' => ['Choose a line', 'no line is chosen', 'Open Pap Seller and choose the Bingwa line.'],
    ];

    protected function casts(): array
    {
        return ['pair_expires_at' => 'datetime', 'last_seen_at' => 'datetime', 'ready_at' => 'datetime', 'stopped_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at?->gt(now()->subMinutes(3)) ?? false;
    }

    /** @return array{string, string} The word on its badge, and the badge's colour. */
    public function condition(): array
    {
        return match (true) {
            $this->stopped_at !== null => ['Stopped', 'cancelled'],
            ! $this->isOnline() => ['Offline', 'cancelled'],
            isset(self::TROUBLES[$this->trouble]) => [self::TROUBLES[$this->trouble][0], 'failed'],
            default => ['Online', 'delivered'],
        };
    }

    /** What to do about it, or null when it sells. */
    public function advice(): ?string
    {
        return match (true) {
            $this->stopped_at !== null => 'It was stopped in the app. Tap Start selling on it to go on.',
            isset(self::TROUBLES[$this->trouble]) => 'It cannot sell because '.self::TROUBLES[$this->trouble][1].'. '.self::TROUBLES[$this->trouble][2],
            ! $this->isOnline() => 'Check its power and internet, then open Pap Seller.',
            default => null,
        };
    }

    #[Scope]
    protected function paired(Builder $query): void
    {
        $query->whereNotNull('token_hash')->whereNull('revoked_at');
    }

    /** Paired phones that can send a bundle, if they were seen lately. */
    #[Scope]
    protected function able(Builder $query): void
    {
        $query->paired()->whereNull('stopped_at')->whereNull('trouble');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
