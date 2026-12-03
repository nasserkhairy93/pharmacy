<?php

namespace App\Services;

/**
 * Reads the dosage form, pack size and strength out of a trade name the way the Egyptian
 * catalog writes it: "PANADOL ADVANCE 500 MG 24 F.C.TABS." -> tab / 24 TAB / 500 MG.
 * Nothing is invented: when the name does not say, the field stays null.
 */
class DrugName
{
    /** Longest key first, so F C TABS is not read as TABS and TABS is not read as TAB. */
    private const FORMS = [
        'FILM COATED TABLETS' => 'tab', 'FILM COATED TABLET' => 'tab', 'FILM COATED TABS' => 'tab',
        'FILM COATED TAB' => 'tab', 'F C TABLETS' => 'tab', 'F C TABS' => 'tab', 'F C TAB' => 'tab',
        'TABLETS' => 'tab', 'TABLET' => 'tab', 'TABS' => 'tab', 'TAB' => 'tab',
        'CAPSULES' => 'cap', 'CAPSULE' => 'cap', 'CAPS' => 'cap', 'CAP' => 'cap',
        'SUPPOSITORIES' => 'supp', 'SUPPOSITORY' => 'supp', 'SUPPOSIT' => 'supp', 'SUPP' => 'supp',
        'SUSPENSION' => 'susp', 'SUSP' => 'susp',
        'SYRUP' => 'syrup', 'SYR' => 'syrup',
        'INJECTION' => 'inj', 'INJ' => 'inj', 'AMPOULES' => 'amp', 'AMPOULE' => 'amp', 'AMP' => 'amp',
        'VIALS' => 'vial', 'VIAL' => 'vial',
        'SACHETS' => 'sachet', 'SACHET' => 'sachet', 'SACH' => 'sachet',
        'CREAM' => 'cream', 'OINTMENT' => 'oint', 'OINT' => 'oint', 'GEL' => 'gel',
        'LOTION' => 'lotion', 'SHAMPOO' => 'shampoo', 'MOUTHWASH' => 'mouthwash', 'GARGLE' => 'mouthwash',
        'DROPS' => 'drops', 'DROP' => 'drops', 'SPRAY' => 'spray', 'SOLUTION' => 'sol', 'SOL' => 'sol',
        'POWDER' => 'powder', 'PWD' => 'powder', 'INHALER' => 'inhaler', 'PATCHES' => 'patch',
        'PATCH' => 'patch', 'SOAP' => 'soap',
    ];

    /** Units that count pieces, so the number in front of them is the pack. */
    private const COUNTED = ['TAB' => 'TAB', 'CAP' => 'CAP', 'SACHET' => 'SACHET', 'SUPP' => 'SUPP',
        'AMP' => 'AMP', 'VIAL' => 'VIAL', 'PATCH' => 'PATCH', 'PCS' => 'PCS', 'PIECE' => 'PCS',
        'BAG' => 'BAG', 'TUBE' => 'TUBE', 'BOTTLE' => 'BOTTLE'];

    /** Units that can only be a strength; millilitres are a bottle size, never a strength. */
    private const STRENGTH_UNITS = ['MG/ML', 'MG/5ML', 'MCG/ML', 'IU/ML', 'MG', 'MCG', 'GM', 'GRAM',
        'GRAMS', 'G', 'IU', 'MEQ', '%'];

    public static function parse(?string $name): array
    {
        $out = ['dosage_form' => null, 'pack_size' => null, 'pack_unit' => null, 'strength' => null];
        $s = self::norm((string) $name);
        if ($s === '') return $out;

        $out['dosage_form'] = self::form($s);

        // "24 F.C.TABS" reads as "24 TABS" once the coating shorthand is out of the way.
        $t = preg_replace('/\bF\s*C\s*(?=(TAB|CAP))/', '', $s);
        $unit = '(MG\/5ML|MG\/ML|MCG\/ML|IU\/ML|MG|MCG|GRAMS|GRAM|GM|G|ML|L|IU|MEQ|%|TABLETS|TABLET|TABS|TAB|CAPSULES|CAPSULE|CAPS|CAP|SACHETS|SACHET|SUPP|AMPOULES|AMPOULE|AMP|VIALS|VIAL|PATCHES|PATCH|PIECES|PIECE|PCS|BAGS|BAG|TUBES|TUBE|BOTTLES|BOTTLE)';
        preg_match_all('/(\d+(?:\.\d+)?)\s*' . $unit . '/', (string) $t, $m, PREG_SET_ORDER);
        if (!$m) return $out;

        $counted = null;
        $volume = null;
        $strength = null;
        foreach ($m as $hit) {
            $num = $hit[1];
            $u = strtoupper($hit[2]);
            if ($strength === null && in_array($u, self::STRENGTH_UNITS, true)) {
                $strength = self::num($num) . ' ' . $u;
                continue;
            }
            $base = rtrim($u, 'S');
            if (isset(self::COUNTED[$base])) { $counted = [$num, self::COUNTED[$base]]; continue; }
            if ($u === 'ML' || $u === 'L') { $volume = [$num, $u]; }
        }
        if ($counted !== null) {
            $out['pack_size'] = (int) $counted[0];
            $out['pack_unit'] = $counted[1];
        } elseif ($volume !== null) {
            $out['pack_size'] = (int) $volume[0];
            $out['pack_unit'] = $volume[1];
        }
        $out['strength'] = $strength;
        if ($out['dosage_form'] === null && $out['pack_unit'] !== null) {
            $out['dosage_form'] = ['TAB' => 'tab', 'CAP' => 'cap', 'SACHET' => 'sachet', 'SUPP' => 'supp'][$out['pack_unit']] ?? null;
        }

        return $out;
    }

    private static function form(string $s): ?string
    {
        $keys = array_keys(self::FORMS);
        usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($keys as $k) {
            if (preg_match('/(?<![A-Z])' . preg_quote($k, '/') . '(?![A-Z])/', $s)) return self::FORMS[$k];
        }

        return null;
    }

    private static function norm(string $s): string
    {
        $s = mb_strtoupper($s);
        $s = str_replace(['.', ',', '-', '_', '('], ' ', $s);

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    private static function num(string $n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
    }
}
