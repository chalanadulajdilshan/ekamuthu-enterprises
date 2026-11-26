<?php

namespace App\Models;

use App\Services\ItemCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Brand extends Model
{
    protected $fillable = ['name', 'code', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (Brand $b) {
            $b->name = ItemCode::capitalise($b->name);
            $b->code = ItemCode::clean($b->code) ?: ItemCode::suggest($b->name,
                static::where('id', '<>', $b->id ?? 0)->pluck('code')->all());
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
