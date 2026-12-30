<?php

namespace App\Support;

use App\Models\Setting;

/** How people reach our team. Both numbers are set in the control room, under Website. */
final class Contact
{
    public static function call(): ?string
    {
        return Setting::read('support_phone');
    }

    /** A link that opens a WhatsApp chat with us, or null when no number is set. */
    public static function whatsapp(string $text = ''): ?string
    {
        $number = Setting::read('support_whatsapp');

        return $number ? "https://wa.me/$number".($text === '' ? '' : '?text='.rawurlencode($text)) : null;
    }
}
