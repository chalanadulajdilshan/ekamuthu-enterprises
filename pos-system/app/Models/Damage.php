<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Damage extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['damage_date' => 'date'];

    public const REASONS = ['broken' => 'Broken / cracked', 'expired' => 'Expired', 'rusted' => 'Rusted / corroded', 'water' => 'Water damaged', 'missing' => 'Missing / stolen', 'faulty' => 'Faulty (not returnable)', 'other' => 'Other'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
