<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Key/value store settings. All settings are loaded with ONE query and cached
 * forever; the cache is flushed whenever a setting is saved.
 */
class Setting extends Model
{
    public $incrementing = false;
    public $timestamps = false;
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    protected $fillable = ['key', 'value'];

    public const DEFAULTS = [
        'store_name' => 'Hardware Store',
        'store_address' => '',
        'store_phone' => '',
        'currency' => 'LKR',
        'tax_rate' => '0',
        'tax_label' => 'VAT',
        'receipt_footer' => 'Thank you! Come again.',
        'products_per_page' => '10',
        'allow_negative_stock' => '0',
        'cost_from_sell_pct' => '40',
        // Public website (/shop)
        'site_tagline' => '',
        'site_about' => '',
        'site_email' => '',
        'site_whatsapp' => '',
        'site_hours' => '',
        'site_hide_unpriced' => '0',
    ];

    public static function allValues(): array
    {
        // DEFAULTS are merged on every read, not only inside the cache: a cache written by an
        // older release (before a new setting existed) must not break pages that read it.
        return array_merge(self::DEFAULTS, Cache::rememberForever('settings.all', function () {
            return array_merge(self::DEFAULTS, static::query()->pluck('value', 'key')->all());
        }));
    }

    public static function val(string $key, $default = null)
    {
        return self::allValues()[$key] ?? $default;
    }

    public static function store(array $values): void
    {
        foreach ($values as $k => $v) {
            static::query()->updateOrInsert(['key' => $k], ['value' => $v]);
        }
        Cache::forget('settings.all');
    }
}
