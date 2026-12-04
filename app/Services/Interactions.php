<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Offline prescribing warnings: drug interactions, duplicate therapy, pregnancy, and allergies.
 * The rules travel with the app (resources/data/interactions.json); nothing is fetched online.
 * These are prompts for the pharmacist, not a decision: the sale still goes through.
 */
class Interactions
{
    private static ?array $rules = null;

    public static function rules(): array
    {
        if (self::$rules === null) {
            $path = resource_path('data/interactions.json');
            self::$rules = is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
        }

        return self::$rules;
    }

    /** "CHLORPHENIRAMINE+PARACETAMOL(ACETAMINOPHEN)" into ["CHLORPHENIRAMINE","PARACETAMOL","ACETAMINOPHEN"]. */
    public static function ingredients(string $text): array
    {
        $text = strtoupper($text);
        $text = str_replace(['(', ')', '/', ',', ';', '+', '&'], ' ', $text);
        $out = [];
        foreach (preg_split('/\s+/', $text) as $word) {
            $word = trim($word, " .-\t");
            if ($word === '' || mb_strlen($word) < 4) continue;
            if (preg_match('/^\d/', $word)) continue;          // 500MG, 20TABS
            $out[$word] = true;
        }

        return array_keys($out);
    }

    /** Which class names a token belongs to (a token may be in more than one). */
    private static function classesOf(array $tokens): array
    {
        $classes = [];
        foreach (self::rules()['classes'] ?? [] as $class => $members) {
            foreach ($members as $member) {
                $member = strtoupper($member);
                foreach ($tokens as $token) {
                    if ($token === $member) $classes[$class] = true;
                }
            }
        }

        return array_keys($classes);
    }

    /** A rule side matches when any of its names is a token or a class the tokens belong to. */
    private static function sideHits(array $side, array $tokens, array $classes): bool
    {
        foreach ($side as $name) {
            $name = strtoupper($name);
            if (in_array($name, $tokens, true)) return true;
            if (in_array($name, $classes, true)) return true;
        }

        return false;
    }

    /**
     * Check what is about to be handed over.
     * $items: [['id'=>int,'name'=>string,'ingredient'=>string], ...]
     */
    public function check(array $items, string $allergies = '', bool $pregnant = false): array
    {
        $rules = self::rules();
        $parsed = [];
        foreach ($items as $it) {
            $tokens = self::ingredients((string) ($it['ingredient'] ?? ''));
            $parsed[] = ['name' => (string) ($it['name'] ?? ''), 'tokens' => $tokens, 'classes' => self::classesOf($tokens)];
        }
        $warnings = [];

        // 1) interactions between two items on this invoice
        foreach ($parsed as $i => $a) {
            foreach ($parsed as $j => $b) {
                if ($j <= $i) continue;
                foreach ($rules['interactions'] ?? [] as $rule) {
                    $hit = (self::sideHits($rule['a'], $a['tokens'], $a['classes']) && self::sideHits($rule['b'], $b['tokens'], $b['classes']))
                        || (self::sideHits($rule['a'], $b['tokens'], $b['classes']) && self::sideHits($rule['b'], $a['tokens'], $a['classes']));
                    if (!$hit) continue;
                    $warnings[] = ['kind' => 'interaction', 'severity' => $rule['severity'] ?? 'medium',
                        'message' => $rule['ar'] ?? '', 'drugs' => [$a['name'], $b['name']]];
                }
            }
        }

        // 2) two items from the same family: duplicated therapy
        $seen = [];
        foreach ($parsed as $p) {
            foreach ($p['classes'] as $class) {
                if (isset($seen[$class]) && $seen[$class] !== $p['name']) {
                    $warnings[] = ['kind' => 'duplicate', 'severity' => 'medium',
                        'message' => 'الصنفين من نفس العيلة (' . $class . '): تكرار علاج لنفس الغرض. راجع لو الاتنين مطلوبين.',
                        'drugs' => [$seen[$class], $p['name']]];
                }
                $seen[$class] = $p['name'];
            }
        }

        // 3) pregnancy
        if ($pregnant) {
            foreach ($parsed as $p) {
                foreach ($rules['pregnancy'] ?? [] as $rule) {
                    if (!self::sideHits($rule['ingredients'], $p['tokens'], $p['classes'])) continue;
                    $warnings[] = ['kind' => 'pregnancy', 'severity' => $rule['severity'] ?? 'medium',
                        'message' => $rule['ar'] ?? '', 'drugs' => [$p['name']]];
                }
            }
        }

        // 4) what the patient says they are allergic to, in Arabic or English
        $said = trim($allergies);
        if ($said !== '') {
            $needle = mb_strtolower($said);
            foreach ($rules['allergy_groups'] ?? [] as $group => $words) {
                $matched = false;
                foreach ($words as $word) {
                    if (mb_strpos($needle, mb_strtolower($word)) !== false) { $matched = true; break; }
                }
                if (!$matched && in_array($group, self::ingredients($said), true)) $matched = true;
                if (!$matched) continue;
                foreach ($parsed as $p) {
                    if (!in_array($group, $p['classes'], true)) continue;
                    $warnings[] = ['kind' => 'allergy', 'severity' => 'high',
                        'message' => 'المريض بيقول عنده حساسية من ' . $said . '، والصنف ده من نفس العيلة. مينفعش يتصرف.',
                        'drugs' => [$p['name']]];
                }
            }
        }

        // strongest first, and the same warning only once
        $order = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($warnings, fn ($x, $y) => ($order[$x['severity']] ?? 9) <=> ($order[$y['severity']] ?? 9));
        $unique = [];
        foreach ($warnings as $w) {
            $key = $w['kind'] . '|' . $w['message'] . '|' . implode(',', $w['drugs']);
            $unique[$key] = $w;
        }

        return ['warnings' => array_values($unique), 'checked' => count($parsed)];
    }

    /** The same check for drug ids, which is what the screen and the sale both hold. */
    public function checkIds(array $drugIds, string $allergies = '', bool $pregnant = false): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $drugIds))));
        if (!$ids) return ['warnings' => [], 'checked' => 0];
        $rows = DB::select('SELECT id, name_en, active_ingredient FROM drugs WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $items = array_map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name_en, 'ingredient' => (string) $r->active_ingredient], $rows);

        return $this->check($items, $allergies, $pregnant);
    }
}
