<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads the business SMS that M-Pesa sends for a Till or Paybill payment.
 * It lives on the server so a change of wording can be fixed without updating every phone.
 */
final class MpesaMessage
{
    private const ACCOUNT = '\bAcc(?:ount|t)?\b';

    /** Where the shop's own balance starts, in every wording seen so far. A name such as "New Hope" is not a balance. */
    private const BALANCE = '[ .]New [a-z\-]+(?: account)? balance\b';

    public function __construct(
        public readonly string $receipt,
        public readonly int $cents,
        public readonly ?string $payerPhone,
        public readonly ?string $payerName,
        public readonly ?string $account,
        public readonly ?Carbon $paidAt,
    ) {}

    public static function parse(string $text): ?self
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));

        if (self::isReversal($text)
            || ! preg_match('/^([A-Z0-9]{10}) Confirmed\b/i', $text, $code)
            || ! preg_match('/(?:Ksh|KES)\.? ?([\d,]+(?:\.\d{1,2})?) received from (.+?)(?=(?<=\w\w)\.(?: |$|New\b)| on \d| (?:for )?'.self::ACCOUNT.'|'.self::BALANCE.'|\.?$)/i', $text, $paid)) {
            return null;
        }

        $phone = preg_match('/(?<!\d)(?:\+?254|0)[17]\d{8}(?!\d)/', $paid[2], $p) ? $p[0] : null;
        $name = trim(preg_replace('/[+\d*]{6,}|\s-\s/', ' ', $paid[2]), ' -.');
        $account = preg_match('/(?<!New )'.self::ACCOUNT.'(?! ?balance)\.?(?: Number\b| No\b\.?)? ?[:#]? ?([\w +\-]+?)(?='.self::BALANCE.'| on \d|\.(?: |New\b)|\.?$)/i', $text, $a) ? trim($a[1]) : null;

        return new self(strtoupper($code[1]), Money::cents($paid[1]), Phone::normalize($phone), $name !== '' ? mb_substr($name, 0, 100) : null, $account ? mb_substr($account, 0, 50) : null, self::time($text));
    }

    public static function isReversal(string $text): bool
    {
        return (bool) preg_match('/\brevers(?:ed|al)\b/i', $text);
    }

    /** @return list<string> */
    public static function codes(string $text): array
    {
        preg_match_all('/\b(?=[A-Z0-9]*\d)(?=[A-Z0-9]*[A-Z])[A-Z0-9]{10}\b/', strtoupper($text), $m);

        return array_values(array_unique($m[0]));
    }

    private static function time(string $text): ?Carbon
    {
        if (! preg_match('#(\d{1,2}/\d{1,2}/)(?:20)?(\d{2}) at (\d{1,2})[:.](\d{2}) ?([AP]M)#i', $text, $m)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('j/n/y g:iA', "$m[1]$m[2] $m[3]:$m[4]".strtoupper($m[5]), 'Africa/Nairobi')->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
