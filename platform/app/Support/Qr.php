<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** Draws a QR code as one SVG picture, with the empty border that phone cameras need. */
final class Qr
{
    public static function svg(string $text, string $label = ''): string
    {
        $dots = Encoder::encode($text, ErrorCorrectionLevel::M())->getMatrix();
        $size = $dots->getWidth();
        $path = '';
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                for ($run = 0; $x + $run < $size && $dots->get($x + $run, $y) === 1; $run++);
                if ($run) {
                    $path .= 'M'.($x + 4).' '.($y + 4)."h{$run}v1h-{$run}z";
                    $x += $run;
                }
            }
        }
        $all = $size + 8;
        $name = $label === '' ? 'aria-hidden="true"' : 'role="img" aria-label="'.e($label).'"';

        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $all $all\" width=\"$all\" height=\"$all\" shape-rendering=\"crispEdges\" $name><rect width=\"$all\" height=\"$all\" fill=\"#fff\"/><path d=\"$path\" fill=\"#0B3B2A\"/></svg>";
    }
}
