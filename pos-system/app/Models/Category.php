<?php

namespace App\Models;

use App\Services\ItemCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class Category extends Model
{
    protected $fillable = ['name', 'code', 'icon', 'sort_order', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (Category $c) {
            $c->name = ItemCode::capitalise($c->name);
            $c->code = ItemCode::clean($c->code) ?: ItemCode::suggest($c->name,
                static::where('id', '<>', $c->id ?? 0)->whereNotNull('code')->pluck('code')->all());
        });
        static::saved(fn () => Cache::forget('categories.active'));
        static::deleted(fn () => Cache::forget('categories.active'));
    }

    /** Active categories for POS tabs / dropdowns – cached, flushed on change. */
    public static function activeCached()
    {
        return Cache::rememberForever('categories.active', fn () => static::query()
            ->where('is_active', true)->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'icon']));
    }

    public function subCategories(): HasMany
    {
        return $this->hasMany(SubCategory::class)->orderBy('name');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
