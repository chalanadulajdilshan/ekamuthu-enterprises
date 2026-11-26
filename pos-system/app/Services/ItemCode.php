<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Short codes for categories / sub categories / brands, and product codes built
 * from them: category code + sub category code + brand code + "-" + running no.
 *   Electrical (EL) / Switches (SW) / Orange (OR)  ->  ELSWOR-0001
 */
class ItemCode
{
    /** "electric wire" -> "Electric wire" (only the first letter is touched). */
    public static function capitalise(?string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /** Clean a typed code: upper-case letters/digits only, max 4. */
    public static function clean(?string $code): string
    {
        return substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code)), 0, 4);
    }

    /**
     * Suggest a code from a name: first two letters, or another free pair when taken.
     *
     * @param  string[]  $taken  codes already used in the same scope
     */
    public static function suggest(string $name, array $taken): string
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $name)) ?: 'X';
        $base = str_pad(substr($letters, 0, 2), 2, 'X');
        if (! in_array($base, $taken, true)) {
            return $base;
        }
        foreach (array_merge(str_split(substr($letters, 2)), range(1, 9)) as $ch) {
            $try = $letters[0].$ch;
            if (! in_array($try, $taken, true)) {
                return $try;
            }
        }
        for ($n = 10; ; $n++) {
            $try = substr($letters, 0, 1).$n;
            if (! in_array($try, $taken, true)) {
                return $try;
            }
        }
    }

    /** Next free product code for a category / sub category / brand prefix. */
    public static function nextProductCode(string $prefix, ?int $ignoreProductId = null): string
    {
        $prefix = strtoupper($prefix).'-';
        $codes = DB::table('products')->where('code', 'like', $prefix.'%')
            ->when($ignoreProductId, fn ($q) => $q->where('id', '<>', $ignoreProductId))
            ->pluck('code');

        $max = 0;
        foreach ($codes as $c) {
            $tail = substr($c, strlen($prefix));
            if (ctype_digit($tail)) {
                $max = max($max, (int) $tail);
            }
        }

        return $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
    }
}
