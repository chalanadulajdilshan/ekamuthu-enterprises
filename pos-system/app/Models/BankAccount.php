<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['is_default' => 'boolean', 'is_active' => 'boolean', 'opening_date' => 'date'];

    public function label(): string
    {
        return $this->name.($this->account_no ? ' ('.$this->account_no.')' : '');
    }

    /** The account card / bank sales and unassigned bank payments go to. */
    public static function defaultId(): ?int
    {
        return static::where('is_active', true)->orderByDesc('is_default')->orderBy('id')->value('id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}
