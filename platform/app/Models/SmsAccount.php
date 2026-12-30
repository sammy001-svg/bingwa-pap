<?php

namespace App\Models;

use App\Services\Onfon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A shop's own Onfon account, for the receipts of its customers. The keys are used by the server only and never shown again. */
// Only ever written by SmsController, after Onfon has accepted a message.
#[Unguarded]
class SmsAccount extends Model
{
    protected $hidden = ['api_key', 'access_key'];

    protected function casts(): array
    {
        return ['api_key' => 'encrypted', 'access_key' => 'encrypted'];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    /** @return array{client_id: string, key: string, access_key: ?string, sender: string}|null in the shape of config('services.onfon'), or null when APP_KEY has changed */
    public function keys(): ?array
    {
        try {
            return ['client_id' => $this->client_id, 'key' => $this->api_key, 'access_key' => $this->access_key, 'sender' => $this->sender];
        } catch (DecryptException) {
            return null;
        }
    }

    /** Why the newest receipt did not leave, or null when it did. A test that arrived settles it too, but a failed test says nothing about the saved keys. */
    public function lastProblem(): ?string
    {
        $last = SmsLog::where('agent_id', $this->agent_id)->where(fn ($q) => $q->where('kind', 'receipt')->orWhere('status', 'sent'))->latest('id')->first();

        return $last?->status === 'failed' ? $last->reason : null;
    }

    public function onfon(): Onfon
    {
        return new Onfon($this->keys() ?? []);
    }
}
