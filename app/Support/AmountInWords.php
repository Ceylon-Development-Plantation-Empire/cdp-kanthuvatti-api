<?php

namespace App\Support;

use App\Models\Setting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Lang;

/**
 * Money in words, Indian system. This class holds only the rules: crore, lakh, thousand and hundred
 * grouping, and joining each part to the next. Every word is in lang/{locale}/numbers.php.
 */
class AmountInWords
{
    /** The number alone, with paise when there are any. */
    public static function of(string|int $amount, string $locale): string
    {
        $words = Lang::get('numbers', [], $locale);
        [$rupees, $paise] = explode('.', (string) BigDecimal::of($amount)->toScale(2, RoundingMode::HALF_UP));
        $rupees = (int) $rupees;
        $paise = (int) $paise;

        if ($paise === 0) {
            return self::number($rupees, $words);
        }
        $small = strtr($words['paise'], [':words' => self::number($paise, $words)]);

        return $rupees === 0 ? $small : strtr($words['and_paise'], [':rupees' => self::number($rupees, $words), ':paise' => $small]);
    }

    /** As it reads on a document, inside the wording of the settings ("ரூபாய் … மட்டும்"). */
    public static function wording(string|int $amount, string $locale, ?int $branchId = null): string
    {
        return trim(implode(' ', [
            (string) Setting::get("documents.words_prefix_{$locale}", $branchId),
            self::of($amount, $locale),
            (string) Setting::get("documents.words_suffix_{$locale}", $branchId),
        ]));
    }

    private static function number(int $n, array $words): string
    {
        if ($n === 0) {
            return $words['below_hundred'][0];
        }
        $join = fn (string $word) => self::join($word, $words['join']);
        $part = fn (string $word) => [$word, $join($word)]; // as the last part, and with more after it
        $count = fn (int $c) => $c < 100 ? ($words['before_noun'][$c] ?? $words['below_hundred'][$c]) : self::number($c, $words);

        $parts = [];
        if ($crore = intdiv($n, 10000000)) {
            $parts[] = $part($count($crore).' '.$words['crore']);
        }
        if ($lakh = intdiv($n % 10000000, 100000)) {
            $parts[] = $part($count($lakh).' '.$words['lakh']);
        }
        if ($thousand = intdiv($n % 100000, 1000)) {
            $parts[] = $part($words['thousands'][$thousand]);
        }
        if ($hundred = intdiv($n % 1000, 100)) {
            $parts[] = $words['hundreds'][$hundred];
        }
        if ($rest = $n % 100) {
            $parts[] = $part($words['below_hundred'][$rest]);
        }
        $last = array_pop($parts);

        return implode(' ', [...array_column($parts, 1), $last[0]]);
    }

    /** @param  array<string, string>  $rules  ending => what it becomes */
    private static function join(string $word, array $rules): string
    {
        foreach ($rules as $ending => $becomes) {
            if (str_ends_with($word, $ending)) {
                return substr($word, 0, -strlen($ending)).$becomes;
            }
        }

        return $word;
    }
}
