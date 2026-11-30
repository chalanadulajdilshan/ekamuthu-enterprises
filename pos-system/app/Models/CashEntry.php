<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CashEntry extends Model
{
    public const UPDATED_AT = null;
    protected $guarded = ['id'];

    /** type => [label, direction] */
    public const TYPES = [
        'float' => ['Opening float / cash added', 'in'],
        'withdrawal' => ['Bank withdrawal', 'in'],
        'income' => ['Other income', 'in'],
        'drawer_over' => ['Cash drawer over', 'in'],
        'preturn' => ['Supplier refund', 'in'],
        'expense' => ['Expense', 'out'],
        'deposit' => ['Bank deposit', 'out'],
        'drawing' => ['Owner drawing', 'out'],
        'other' => ['Other payment', 'out'],
        'drawer_short' => ['Cash drawer short', 'out'],
    ];

    /** Types the cash book's Cash In / Cash Out forms offer (the rest are made by other screens). */
    public const MANUAL = ['float', 'withdrawal', 'income', 'expense', 'deposit', 'drawing', 'other'];

    public static function typesFor(string $direction): array
    {
        return array_map(fn ($t) => $t[0], array_filter(self::TYPES,
            fn ($t, $k) => $t[1] === $direction && in_array($k, self::MANUAL, true), ARRAY_FILTER_USE_BOTH));
    }
}
