<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\Bundle;
use App\Models\Offer;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** What search engines and link previews are told. A page that gives the layout a $seo is public; every other page stays out of Google. */
final class Seo
{
    /** Longer ones are usually cut off in search results. The name of the site, 13 letters more, comes after the title. */
    public const TITLE_MAX = 47;

    public const ABOUT_MAX = 160;

    private const TITLE = 'Sell Bingwa Sokoni bundles automatically';

    private const ABOUT = 'Customers pay your Till or Paybill and your phone sends the data, minutes or SMS bundle by itself, day and night. For Bingwa Sokoni agents in Kenya.';

    /** Our own words for the home page. @return array{seo_title: string, seo_about: string} */
    public static function words(): array
    {
        return ['seo_title' => self::TITLE, 'seo_about' => self::ABOUT];
    }

    /** The home page. The admin can change its words under Website. @return array{title: string, about: string, path: string, image: string, alt: string} */
    public static function home(): array
    {
        return [
            'title' => Setting::read('seo_title') ?? self::TITLE,
            'about' => Setting::read('seo_about') ?? self::ABOUT,
            'path' => '/',
            'image' => 'share',
            'alt' => 'Bingwa Pap: your Paybill sells bundles while you rest',
        ];
    }

    /** The one address of a page. It is the same with or without www, and whatever stands behind the question mark. */
    public static function link(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }

    /** The team behind the site. @return array<string, mixed> */
    public static function us(): array
    {
        $call = Contact::call();

        return ['@type' => 'Organization', '@id' => self::link('/#us'), 'name' => 'Bingwa Pap', 'url' => self::link('/'), 'logo' => self::link('img/icon-512.png')]
            + ($call ? ['contactPoint' => ['@type' => 'ContactPoint', 'contactType' => 'customer support', 'telephone' => "+$call", 'areaServed' => 'KE']] : []);
    }

    /**
     * A shop's own page, for its customers. It says what the page itself shows, never more.
     *
     * @param  Collection<int, Offer>  $offers
     * @return array<string, mixed>
     */
    public static function shop(Agent $agent, Collection $offers): array
    {
        $path = $agent->posterUrl(false);
        $kinds = Bundle::byKind($offers)->keys()->map(fn ($kind) => ['data' => 'data', 'tunukiwa' => 'data', 'minutes' => 'minutes', 'sms' => 'SMS'][$kind])->unique()->join(', ', ' and ') ?: 'bundles';
        $from = $offers->isEmpty() ? '' : ' From '.Money::kes($offers->min('price_cents')).'.';
        $pay = ($agent->pay_type === 'till' ? 'Till' : 'Paybill').' '.$agent->pay_number;

        return [
            'title' => Str::limit($agent->shop_name, 40, '…').': buy bundles with M-Pesa',
            'about' => Str::limit("Buy $kinds from $agent->shop_name in $agent->town.$from Pay $pay with M-Pesa and the bundle arrives by itself.", self::ABOUT_MAX - 1, '…', true),
            'path' => $path,
            'image' => 'share-shop',
            'alt' => 'Buy data, minutes and SMS with M-Pesa',
            'data' => array_filter([
                '@type' => 'Store',
                'name' => $agent->shop_name,
                'url' => self::link($path),
                'image' => self::link('img/share-shop.png'),
                'telephone' => $agent->contact_phone ? "+$agent->contact_phone" : null,
                'address' => ['@type' => 'PostalAddress', 'addressLocality' => $agent->town, 'addressCountry' => 'KE'],
                'paymentAccepted' => 'M-Pesa',
                'currenciesAccepted' => 'KES',
                'makesOffer' => $offers->map(fn ($offer) => ['@type' => 'Offer', 'name' => $offer->bundle->title(), 'price' => number_format($offer->price_cents / 100, 2, '.', ''), 'priceCurrency' => 'KES'])->values()->all(),
            ]),
        ];
    }

    /** Facts for Google in its own format. Signs that could end the script tag are written another way. */
    public static function json(array $facts): string
    {
        return json_encode(['@context' => 'https://schema.org'] + $facts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** People paste either the code or the whole tag that Google or Bing shows them. */
    public static function code(string $typed): ?string
    {
        $code = preg_match('/content\s*=\s*["\']?([^"\'\s>]+)/i', $typed, $found) ? $found[1] : trim($typed);

        return preg_match('/^[\w\-]{10,100}$/D', $code) ? $code : null;
    }
}
