<?php

namespace App\Services;

/**
 * Arabic text helpers for search.
 *
 * Two keys are stored per drug and both are searched:
 *  - key:      lowercase, diacritics and tatweel removed, letter shapes unified (أإآ → ا، ى → ي، ة → ه)
 *  - skeleton: the same, with the long vowels ا و ي and ه removed as well
 *
 * The skeleton is what makes a cashier's spelling find the catalog: "بنادول" and "بانادول" both
 * collapse to "بندل", so typing the name the way it is said returns the drug instead of nothing.
 */
class Arabic
{
    private const DIACRITICS = [
        "\u{064B}", "\u{064C}", "\u{064D}", "\u{064E}", "\u{064F}", "\u{0650}", "\u{0651}",
        "\u{0652}", "\u{0653}", "\u{0654}", "\u{0655}", "\u{0670}", "\u{0640}",
    ];

    private const SHAPES = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و',
        'ة' => 'ه', 'ﻻ' => 'لا', 'ﻷ' => 'لا', 'ﻹ' => 'لا',
    ];

    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    /** Letters only, no long vowels: the loose key used when the exact key finds nothing. */
    public static function skeleton(string $text): string
    {
        $key = self::key($text);
        $key = str_replace(['ا', 'و', 'ي', 'ه', 'ء'], '', $key);

        return trim(preg_replace('/\s+/u', ' ', $key) ?? '');
    }

    /** The search key: normalised letters and digits, single spaces. */
    public static function key(string $text): string
    {
        $text = str_replace(self::DIACRITICS, '', $text);
        $text = strtr($text, self::SHAPES);
        $text = strtr($text, self::DIGITS);
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /** The text a drug is found by: its English name, Arabic name and active ingredient. */
    public static function searchKey(string $nameEn, string $nameAr = '', string $ingredient = '', string $manufacturer = ''): string
    {
        return self::key($nameEn . ' ' . $nameAr . ' ' . $ingredient . ' ' . $manufacturer);
    }

    public static function skeletonKey(string $nameEn, string $nameAr = '', string $ingredient = '', string $manufacturer = ''): string
    {
        return self::skeleton($nameEn . ' ' . $nameAr . ' ' . $ingredient . ' ' . $manufacturer);
    }
}
