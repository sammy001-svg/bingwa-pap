<?php

namespace App\Support;

use App\Enums\BundleKind;
use App\Models\Agent;
use App\Models\Bundle;
use App\Models\Offer;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Works out where everything goes on a shop's poster, a 1080 x 1440 picture. Long names and long lists shrink to fit. */
final class Poster
{
    /** Widths of the characters 32 to 126 in Gabarito 800, per 1000 of font size. */
    private const WIDTHS = [260, 284, 419, 698, 565, 799, 644, 215, 352, 352, 436, 670, 293, 370, 286, 507, 570, 371, 524, 542, 596, 542, 568, 506, 556, 568, 286, 292, 670, 670, 670, 545, 865, 651, 586, 691, 655, 529, 511, 710, 671, 265, 557, 639, 493, 859, 698, 734, 577, 734, 593, 574, 580, 660, 644, 997, 682, 627, 585, 340, 507, 338, 670, 558, 568, 513, 572, 511, 572, 532, 347, 574, 555, 261, 269, 530, 278, 837, 554, 560, 572, 572, 375, 457, 410, 555, 526, 772, 542, 566, 488, 334, 258, 334, 670];

    public const SLOGAN = 'Hata ukiwa na Okoa utapata!';

    private const COLUMN = 500;

    private const BOTTOM = 1382;

    public static function width(string $text, float $size): float
    {
        return array_sum(array_map(fn ($c) => self::WIDTHS[mb_ord($c) - 32] ?? 750, mb_str_split($text))) * $size / 1000;
    }

    /** The largest size, up to $size, at which the text is no wider than $room. */
    public static function fit(string $text, float $room, float $size): float
    {
        return round(min($size, $size * $room / max(1, self::width($text, $size))), 2);
    }

    /** @param  Collection<int, Offer>  $offers */
    public static function make(Agent $agent, Collection $offers): array
    {
        $title = self::title($agent->shop_name);
        $end = end($title)['y'] ?? 100;
        $groups = Bundle::byKind($offers);
        $steps = self::steps($agent);

        // Everything below the slogan shares one scale, so a long list gets smaller instead of running off the page.
        $top = $end + 92;
        $notes = $groups->map(fn ($group) => self::note($group));
        $need = $groups->sum(fn ($group) => 48 + 14 + 34 * $group->count()) + 26 * $notes->filter()->count() + 48 + 18 + 27 * count($steps) + 16 * $groups->count();
        $scale = min(1.25, (self::BOTTOM - $top) / $need);
        // A short list leaves room, which is shared out above and between the boxes.
        $spare = max(0, self::BOTTOM - $top - $need * $scale) / ($groups->count() + 1);
        $gap = 16 * $scale + $spare;

        $y = $top + $spare;
        $boxes = [];
        foreach ($groups as $kind => $group) {
            $note = $notes[$kind];
            $height = (48 + 14 + 34 * $group->count() + ($note ? 26 : 0)) * $scale;
            $boxes[] = [
                'kind' => BundleKind::from($kind), 'y' => $y, 'height' => $height, 'note' => $note,
                'rows' => $group->values()->map(function ($offer, $i) use ($y, $scale, $note) {
                    $text = Str::upper($offer->bundle->name.'  '.$offer->bundle->validity).(! $note && $offer->bundle->once_daily ? ' (ONCE A DAY)' : '');

                    return ['y' => $y + (48 + ($note ? 26 : 0) + 4 + 34 * $i) * $scale, 'price' => 'KSH '.number_format($offer->price_cents / 100), 'text' => $text,
                        'size' => self::fit($text, self::COLUMN - 20 - 178 * $scale, 23 * $scale)];
                })->all(),
            ];
            $y += $height + $gap;
        }

        return [
            'title' => $title,
            'slogan' => ['text' => $slogan = Str::upper($agent->slogan ?? self::SLOGAN), 'y' => $end + 24, 'size' => self::fit($slogan, 452, 32)],
            'boxes' => $boxes,
            'how' => ['y' => $y, 'height' => (48 + 18 + 27 * count($steps)) * $scale, 'steps' => array_map(fn ($step) => ['text' => $step, 'size' => self::fit($step, self::COLUMN - 40 - 34 * $scale, 20 * $scale)], $steps)],
            'scale' => $scale,
            'name' => ['text' => $name = Str::upper($agent->shop_name), 'size' => self::fit($name, 452, 46)],
            'digits' => str_split((string) $agent->pay_number),
            'till' => $agent->pay_type === 'till',
            'contact' => Phone::display($agent->contact_phone ?? $agent->user->phone),
        ];
    }

    /** The shop name on one to three lines, each as wide as the column. @return list<array{text: string, size: float, y: float}> */
    private static function title(string $name): array
    {
        $words = preg_split('/\s+/u', trim(Str::upper($name)), -1, PREG_SPLIT_NO_EMPTY);
        while (count($words) > 3) {
            // Join the two neighbours that make the shortest line.
            $pairs = array_map(fn ($i) => self::width($words[$i].' '.$words[$i + 1], 1), range(0, count($words) - 2));
            $at = array_search(min($pairs), $pairs, true);
            array_splice($words, $at, 2, [$words[$at].' '.$words[$at + 1]]);
        }
        $sizes = array_map(fn ($word) => self::fit($word, self::COLUMN, 168), $words);
        $shrink = min(1, 300 / max(1, array_sum($sizes) * .8));
        $y = 32;

        return array_map(function ($word, $size) use (&$y, $shrink) {
            $size *= $shrink;

            return ['text' => $word, 'size' => $size, 'y' => $y += $size * .8];
        }, $words, $sizes);
    }

    private static function note(Collection $offers): ?string
    {
        $rules = $offers->map(fn ($offer) => $offer->bundle->once_daily)->unique();

        return $rules->count() > 1 ? null : match ($rules->first()) {
            true => 'BUY ONCE A DAY PER LINE',
            false => 'BUY MANY TIMES A DAY',
            default => null,
        };
    }

    /** @return list<string> */
    private static function steps(Agent $agent): array
    {
        return $agent->pay_type === 'till'
            ? ['OPEN M-PESA, LIPA NA M-PESA', 'CHOOSE BUY GOODS AND SERVICES', "ENTER TILL NUMBER $agent->pay_number", 'ENTER THE EXACT PRICE', 'ENTER YOUR PIN AND CONFIRM', 'THE NUMBER THAT PAYS GETS THE DEAL']
            : ['OPEN M-PESA, LIPA NA M-PESA', "PAY BILL, BUSINESS NUMBER $agent->pay_number", 'ACCOUNT NUMBER: THE PHONE TO GET THE DEAL', 'ENTER THE EXACT PRICE', 'ENTER YOUR PIN AND CONFIRM', 'YOUR DEAL COMES BY ITSELF'];
    }
}
