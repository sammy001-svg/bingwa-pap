<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Request;

/** Kenyan mobile numbers. People may type them in any usual way; we keep and send only 2547XXXXXXXX and 2541XXXXXXXX. */
final class Phone
{
    private const LIKE = '0712 345 678 or +254 712 345 678.';

    /** Returns 2547XXXXXXXX / 2541XXXXXXXX, or null when it is not a Kenyan mobile number. */
    public static function normalize(?string $input): ?string
    {
        // Spaces, dashes and dots, and the hidden signs that come along when a number is copied from the contacts.
        $digits = preg_replace('/^\s*tel:|[\p{Z}\p{C}\p{Pd}()+.,\/]/iu', '', (string) $input);

        // Many people keep the zero after the country code: +254 0712 345 678.
        return preg_match('/^(?:0{0,2}254)?0?([17]\d{8})$/D', (string) $digits, $m) ? '254'.$m[1] : null;
    }

    /** What is wrong with a number that normalize() refused, in words that help to correct it. */
    public static function problem(?string $input): string
    {
        $input = (string) $input;
        if (preg_match('/^\W*(?:\+|00)\W*(?!254)\d/', $input)) {
            return 'Only Kenyan mobile numbers work here, such as '.self::LIKE;
        }
        $own = preg_replace('/^(?:0{0,2}254)?0?(?=[17])/', '', preg_replace('/\D/', '', $input));
        $off = strlen($own) - 9;
        if (! preg_match('/^[17]/', $own) || $off === 0 || abs($off) > 6) {
            return 'Enter a Kenyan mobile number, such as '.self::LIKE;
        }

        return 'That number has '.abs($off).' '.(abs($off) === 1 ? 'digit' : 'digits').' too '.($off < 0 ? 'few' : 'many').'. Type it like '.self::LIKE;
    }

    /** Puts the tidy form in place of what was typed. What cannot be read stays as it is, so that the person can correct it. */
    public static function tidy(Request $request, string $field): void
    {
        $typed = $request->input($field);
        if (is_string($typed) && $phone = self::normalize($typed)) {
            $request->merge([$field => $phone]);
        }
    }

    /** A validation rule for a field after tidy(). */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) || ! self::normalize($value)) {
                $fail(self::problem(is_string($value) ? $value : null));
            }
        };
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
