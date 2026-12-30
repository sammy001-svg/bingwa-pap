<?php

namespace App\Support;

final class Money
{
    public static function kes(int $cents): string
    {
        return 'KES '.number_format($cents / 100, $cents % 100 ? 2 : 0);
    }

    /** "1,250.50" to 125050, without floating point. */
    public static function cents(string $amount): int
    {
        [$whole, $part] = array_pad(explode('.', str_replace(',', '', $amount)), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($part, 0, 2), 2, '0');
    }
}
