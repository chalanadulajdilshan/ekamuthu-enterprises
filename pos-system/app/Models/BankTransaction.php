<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankTransaction extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];
    protected $casts = ['txn_date' => 'date'];

    /** type => [label, direction] */
    public const TYPES = [
        'interest' => ['Interest received', 'in'],
        'transfer_in' => ['Transfer in', 'in'],
        'cheque_in' => ['Cheque deposited', 'in'],
        'other_in' => ['Other credit', 'in'],
        'charge' => ['Bank charges', 'out'],
        'transfer_out' => ['Transfer out', 'out'],
        'other_out' => ['Other debit', 'out'],
    ];

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
