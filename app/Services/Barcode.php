<?php

namespace App\Services;

/**
 * Barcodes without a library and without the internet: Code 39 as an SVG the thermal printer can
 * draw. Narrow bars are 1 module, wide bars 3, one narrow gap between characters.
 */
class Barcode
{
    private const CODE39 = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn', '4' => 'nnnwwnnnw',
        '5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw', '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn',
        'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw', 'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw', 'E' => 'wnnnwwnnn',
        'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn', 'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn',
        'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww', 'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww', 'O' => 'wnnnwnnwn',
        'P' => 'nnwnwnnwn', 'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
        'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw', 'Y' => 'wwnnwnnnn',
        'Z' => 'nwwnwnnnn', '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '$' => 'nwnwnwnnn',
        '/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn', '%' => 'nnnwnwnwn', '*' => 'nwnnwnwnn',
    ];

    /** A barcode we are willing to store: letters, digits and dash, 4 to 32 of them. */
    public static function sanitize(string $code): string
    {
        $c = preg_replace('/\s+/', '', mb_strtoupper(trim($code)));
        if ($c === '' || !preg_match('/^[0-9A-Z\-]{4,32}$/', $c)) {
            throw new PharmacyException('الباركود لازم من 4 لـ32 حرف إنجليزي أو رقم (والشرطة مسموحة)', 422);
        }

        return $c;
    }

    /** The barcode as SVG, ready to drop into the label. */
    public static function code39(string $data, int $narrow = 2, int $height = 44): string
    {
        $data = mb_strtoupper(trim($data));
        if ($data === '') throw new PharmacyException('مفيش باركود يتطبع', 422);
        $chars = str_split('*' . $data . '*');
        $bars = [];
        foreach ($chars as $i => $ch) {
            if (!isset(self::CODE39[$ch])) throw new PharmacyException('الحرف ده مش بينطبع كباركود: ' . $ch, 422);
            if ($i > 0) $bars[] = [1, false];
            foreach (str_split(self::CODE39[$ch]) as $j => $el) {
                $bars[] = [$el === 'w' ? 3 : 1, $j % 2 === 0];
            }
        }
        $modules = array_sum(array_map(fn ($b) => $b[0], $bars));
        $w = $modules * $narrow;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $height . '" viewBox="0 0 ' . $w . ' ' . $height . '" preserveAspectRatio="none">'
            . '<rect width="' . $w . '" height="' . $height . '" fill="#fff"/>';
        $x = 0;
        foreach ($bars as [$mw, $isBar]) {
            if ($isBar) {
                $svg .= '<rect x="' . ($x * $narrow) . '" y="0" width="' . ($mw * $narrow) . '" height="' . $height . '" fill="#000"/>';
            }
            $x += $mw;
        }

        return $svg . '</svg>';
    }

    /** Every pattern must be 9 elements with exactly 3 wide, or the barcode will not scan. */
    public static function patternsOk(): bool
    {
        foreach (self::CODE39 as $ch => $p) {
            if (strlen($p) !== 9 || substr_count($p, 'w') !== 3 || preg_match('/[^nw]/', $p)) return false;
        }

        return true;
    }
}
