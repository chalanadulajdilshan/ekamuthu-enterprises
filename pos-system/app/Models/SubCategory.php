<?php

namespace App\Models;

use App\Services\ItemCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SubCategory extends Model
{
    protected $fillable = ['category_id', 'name', 'code', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (SubCategory $s) {
            $s->name = ItemCode::capitalise($s->name);
            $s->code = ItemCode::clean($s->code) ?: ItemCode::suggest($s->name,
                static::where('category_id', $s->category_id)->where('id', '<>', $s->id ?? 0)->pluck('code')->all());
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
