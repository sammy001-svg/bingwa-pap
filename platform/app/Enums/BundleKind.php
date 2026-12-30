<?php

namespace App\Enums;

/** What a customer gets. Every kind is sold the same way: one exact price, one path through the menu. */
enum BundleKind: string
{
    case Data = 'data';
    /** Safaricom's personal data offers, sold through a menu of their own. */
    case Tunukiwa = 'tunukiwa';
    case Minutes = 'minutes';
    case Sms = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::Data => 'Data',
            self::Tunukiwa => 'Tunukiwa',
            self::Minutes => 'Talk minutes',
            self::Sms => 'SMS',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Data => 'globe',
            self::Tunukiwa => 'gift',
            self::Minutes => 'call',
            self::Sms => 'chat',
        };
    }
}
