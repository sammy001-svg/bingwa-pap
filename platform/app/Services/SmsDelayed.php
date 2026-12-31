<?php

namespace App\Services;

use Throwable;

/** The SMS service was away for a moment, so trying again can help. */
class SmsDelayed extends SmsFailed
{
    /**
     * @param  bool  $unsent  the text certainly never left us
     * @param  bool  $slow  the text left us but the answer never came, so it may still arrive
     */
    public function __construct(string $message, public readonly bool $unsent = false, public readonly bool $slow = false, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
