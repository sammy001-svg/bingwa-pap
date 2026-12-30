<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop's own Daraja keys. They are used by the server only and never shown again. */
// Only ever written by MpesaController, after the keys have been checked.
#[Unguarded]
class MpesaAccount extends Model
{
    protected $hidden = ['consumer_key', 'consumer_secret', 'passkey'];

    protected function casts(): array
    {
        return ['consumer_key' => 'encrypted', 'consumer_secret' => 'encrypted', 'passkey' => 'encrypted'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** The keys belong to one number only. */
    public function fits(Agent $agent): bool
    {
        return $this->pay_number === $agent->pay_number && $this->pay_type === $agent->pay_type;
    }

    /** @return array<string, ?string>|null in the shape of config('services.mpesa'), or null when APP_KEY has changed */
    public function keys(): ?array
    {
        try {
            return [
                'type' => $this->pay_type,
                'shortcode' => $this->shortcode,
                'till' => $this->pay_type === 'till' ? $this->pay_number : null,
                'key' => $this->consumer_key,
                'secret' => $this->consumer_secret,
                'passkey' => $this->passkey,
            ];
        } catch (DecryptException) {
            return null;
        }
    }
}
