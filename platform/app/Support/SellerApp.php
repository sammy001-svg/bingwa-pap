<?php

namespace App\Support;

/** The Pap Seller app that this website offers. */
final class SellerApp
{
    private static function file(): string
    {
        return public_path('files/PapSeller.apk');
    }

    public static function ready(): bool
    {
        return is_file(self::file());
    }

    /** The practice app, which only exists on the developer's computer. */
    public static function practice(): bool
    {
        return app()->environment('local') && ! self::ready();
    }

    public static function link(): string
    {
        return asset('files/PapSeller.apk').'?v='.filemtime(self::file());
    }

    public static function facts(): string
    {
        return number_format(filesize(self::file()) / 1048576, 1).' MB, updated '.now()->setTimestamp(filemtime(self::file()))->timezone('Africa/Nairobi')->format('j M Y');
    }
}
