<?php

namespace App\Support;

final class Phone
{
    /** Returns 2547XXXXXXXX / 2541XXXXXXXX, or null when it is not a Kenyan mobile number. */
    public static function normalize(?string $input): ?string
    {
        $digits = preg_replace('/[\s\-()+]/', '', (string) $input);

        return preg_match('/^(?:254|0)?([17]\d{8})$/D', $digits, $m) ? '254'.$m[1] : null;
    }

    public static function display(string $phone): string
    {
        return preg_replace('/^254(\d{3})(\d{3})(\d{3})$/', '0$1 $2 $3', $phone);
    }

    public static function masked(string $phone): string
    {
        return '0'.substr($phone, 3, 3).' *** '.substr($phone, -3);
    }
}
