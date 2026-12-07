<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * F152: find Bangla names by typing them in English letters ("badda" finds "বাড্ডা").
 *
 * Both the text and what was typed are turned into a "sound key": the consonants only,
 * written in Latin letters, with letters that sound alike folded together (খ/ক/kh → k,
 * শ/ষ/স/sh → s, জ/য/z → j …) and vowels dropped, because Bangla writes the inherent "o"
 * that English spellings show as a, o or nothing. "উত্তর বাড্ডা" and "uttar badda" both
 * become " tr bd". What was typed must match from the start of a word.
 *
 * The same rules run in PHP (dropdowns, lists) and inside MySQL (table searches) — see
 * sqlKey() — and resources/js/lib/banglaSearch.js mirrors them for the app.
 */
class BanglaSearch
{
    /**
     * Ordered [pattern, replacement] steps after lower-casing. Kept to syntax that PCRE,
     * MySQL's ICU regex engine and JavaScript read the same way.
     *
     * @var list<array{0: string, 1: string}>
     */
    public const RULES = [
        // Separators become one space.
        ['[\s\-_/,.()|:;]+', ' '],
        // Bangla letters written with a nukta (both the single code point and the pair).
        ['য়|য়', ''],
        ['ড়|ড়|ঢ়|ঢ়', 'r'],
        // য-ফলা and ব-ফলা are mostly silent (শ্যামলী = shyamoli, বিশ্ব = bishsho).
        ['্য|্ব', ''],
        // English spellings.
        ['c(?!h)', 'k'],
        ['chh|ch', 'c'],
        ['kh|q', 'k'],
        ['gh', 'g'],
        ['jh|z', 'j'],
        ['th', 't'],
        ['dh', 'd'],
        ['ph', 'f'],
        ['bh|v', 'b'],
        ['sh', 's'],
        ['ng', 'n'],
        ['rh', 'r'],
        ['x', 'ks'],
        // Bangla consonants.
        ['[কখ]', 'k'],
        ['[গঘ]', 'g'],
        ['[ঙংঁণনঞ]', 'n'],
        ['[চছ]', 'c'],
        ['[জঝয]', 'j'],
        ['[টঠতথৎ]', 't'],
        ['[ডঢদধ]', 'd'],
        ['প', 'p'],
        ['ফ', 'f'],
        ['[বভ]', 'b'],
        ['ম', 'm'],
        ['[রঋৃ]', 'r'],
        ['ল', 'l'],
        ['[শষস]', 's'],
        // Bangla digits.
        ['০', '0'], ['১', '1'], ['২', '2'], ['৩', '3'], ['৪', '4'],
        ['৫', '5'], ['৬', '6'], ['৭', '7'], ['৮', '8'], ['৯', '9'],
        // Everything else (vowels, h, w, y, Bangla vowel signs, punctuation) goes.
        ['[^bcdfgjklmnprst0-9 ]', ''],
        // Doubled letters and doubled spaces count once.
        ['(.)\1+', '$1'],
    ];

    /** The sound key of a text, as space-separated words with a leading space. */
    public static function key(?string $text): string
    {
        $out = mb_strtolower((string) $text);

        foreach (self::RULES as [$pattern, $replacement]) {
            $out = preg_replace('~'.$pattern.'~u', $replacement, $out);
        }

        return ' '.trim($out);
    }

    /**
     * The regex (without delimiters) a sound key must contain for the query to match, or
     * null when the query is too short to search by sound. Spaces inside the typed text
     * are optional, so "uttarbadda" still finds "উত্তর বাড্ডা".
     */
    public static function pattern(?string $query): ?string
    {
        $query = trim((string) $query);
        $chars = str_replace(' ', '', self::key($query));

        if (mb_strlen($query) < 2 || $chars === '') {
            return null;
        }

        return ' '.implode(' ?', str_split($chars));
    }

    /** Does the text contain the query, either as typed or by sound? */
    public static function matches(?string $text, ?string $query): bool
    {
        $query = trim((string) $query);

        if ($query === '') {
            return true;
        }

        if (mb_stripos((string) $text, $query) !== false) {
            return true;
        }

        $pattern = self::pattern($query);

        return $pattern !== null && preg_match('/'.$pattern.'/', self::key($text)) === 1;
    }

    /**
     * Keep the options whose label matches. Grouped options ([group => [value => label]])
     * keep their groups.
     *
     * @param  array<int|string, mixed>  $options
     * @return array<int|string, mixed>
     */
    public static function filterOptions(array $options, ?string $query, int $limit = 50): array
    {
        $out = [];
        $count = 0;

        foreach ($options as $value => $label) {
            if ($count >= $limit) {
                break;
            }

            if (is_array($label)) {
                $group = self::filterOptions($label, $query, $limit - $count);
                if ($group !== []) {
                    $out[$value] = $group;
                    $count += count($group);
                }

                continue;
            }

            if (self::matches(strip_tags((string) $label), $query)) {
                $out[$value] = $label;
                $count++;
            }
        }

        return $out;
    }

    /**
     * The SQL that turns a column into its sound key, with its bindings.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function sqlKey(string $column): array
    {
        $sql = 'LOWER(COALESCE('.$column.", ''))";
        $bindings = [];

        foreach (self::RULES as [$pattern, $replacement]) {
            $sql = 'REGEXP_REPLACE('.$sql.', ?, ?)';
            $bindings[] = $pattern;
            $bindings[] = $replacement;
        }

        return ["CONCAT(' ', TRIM(".$sql.'))', $bindings];
    }

    /**
     * Add "column sounds like the query" to a query, joined with OR unless $isFirst.
     * A dotted path ("customer.user.name") searches through the relationship.
     */
    public static function whereSoundsLike(Builder $query, string $path, ?string $search, bool &$isFirst): void
    {
        $pattern = self::pattern($search);

        if ($pattern === null) {
            return;
        }

        $method = $isFirst ? 'where' : 'orWhere';
        $isFirst = false;

        if (str_contains($path, '.')) {
            $relation = (string) str($path)->beforeLast('.');
            $column = (string) str($path)->afterLast('.');

            $query->{$method.'Has'}($relation, fn (Builder $q) => self::applyPattern($q, $q->qualifyColumn($column), $pattern));

            return;
        }

        $query->{$method}(fn (Builder $q) => self::applyPattern($q, $q->qualifyColumn($path), $pattern));
    }

    private static function applyPattern(Builder $query, string $column, string $pattern): void
    {
        [$sql, $bindings] = self::sqlKey($query->getQuery()->getGrammar()->wrap($column));

        $query->whereRaw($sql.' REGEXP ?', [...$bindings, $pattern]);
    }
}
