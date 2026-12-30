<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Unguarded]
class SmsLog extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['code' => 'Sign-in code', 'notice' => 'Agent notice', 'receipt' => 'Customer receipt', 'test' => 'Test'];
}
