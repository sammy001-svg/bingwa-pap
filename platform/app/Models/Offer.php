<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['bundle_id', 'price_cents'])]
class Offer extends Model
{
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }
}
