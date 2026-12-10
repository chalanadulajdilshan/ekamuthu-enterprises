<?php

if (! function_exists('qty')) {
    /** 12.500 -> "12.5", 3.000 -> "3", 0 -> "0" */
    function qty($n, int $decimals = 3): string
    {
        $s = number_format((float) $n, $decimals);

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }
}

if (! function_exists('px')) {
    /**
     * Prefixed table name / alias for use inside RAW SQL fragments.
     * Only matters when DB_PREFIX is set (config: database.connections.mysql.prefix).
     * The query builder adds the prefix automatically, raw strings do not - so raw
     * SQL must go through px().
     */
    function px(string $name): string
    {
        return \Illuminate\Support\Facades\DB::getTablePrefix().$name;
    }
}

if (! function_exists('money')) {
    function money($n): string
    {
        return number_format((float) $n, 2);
    }
}

if (! function_exists('wa_number')) {
    /** WhatsApp number for wa.me links: digits only, Sri Lankan 07x... -> 947x... ('' when not set). */
    function wa_number(?string $raw): string
    {
        $n = preg_replace('/\D/', '', (string) $raw);

        return str_starts_with($n, '0') ? '94'.substr($n, 1) : $n;
    }
}

if (! function_exists('real_brand')) {
    /** Brand name worth showing a customer; null for placeholders like "Other brand" / "No brand". */
    function real_brand(?string $brand): ?string
    {
        return $brand && ! preg_match('/^(other|no|none|general)\b/i', trim($brand)) ? $brand : null;
    }
}

if (! function_exists('main_site_url')) {
    /** Base URL of the main Ekamuthu site (the POS lives in its /pos-system sub-folder). */
    function main_site_url(): string
    {
        return preg_replace('#/pos-system$#', '', rtrim(url('/'), '/'));
    }
}
