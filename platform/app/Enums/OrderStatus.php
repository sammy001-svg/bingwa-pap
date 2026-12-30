<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Queued = 'queued';
    case Sending = 'sending';
    case Delivered = 'delivered';
    case Failed = 'failed';
    /** The phone could not tell whether the bundle went out. A person must look before anything is sent again. */
    case Check = 'check';
    /** The amount matched no offer, or the message left something unclear. */
    case Choose = 'choose';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Check => 'Check first',
            self::Choose => 'Choose offer',
            default => ucfirst($this->value),
        };
    }

    public function needsAgent(): bool
    {
        return in_array($this, self::attention(), true);
    }

    /** @return list<self> */
    public static function attention(): array
    {
        return [self::Failed, self::Check, self::Choose];
    }
}
