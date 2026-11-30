<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Cost price rule: cost = selling price minus a fixed percentage (setting
 * cost_from_sell_pct, 40 by default). 0 turns the rule off, and then cost comes
 * from the item master / weighted average of GRN costs as before.
 */
class Pricing
{
    public static function pct(): float
    {
        return min(max((float) Setting::val('cost_from_sell_pct', 0), 0), 100);
    }

    public static function active(): bool
    {
        return self::pct() > 0;
    }

    public static function costFromSell(float $sell): float
    {
        return round($sell * (1 - self::pct() / 100), 2);
    }
}
