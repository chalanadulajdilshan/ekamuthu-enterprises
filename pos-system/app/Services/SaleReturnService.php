<?php

namespace App\Services;

use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales return: items brought back from a completed bill.
 *
 *  - Only lines of that bill, and never more than (sold - already returned) per line.
 *  - Refund = qty x bill price, with the bill's discount and tax applied pro rata
 *    (factor = bill total / bill subtotal), so returning a whole bill refunds its total.
 *  - Stock comes back with type 'return'. Refund is cash (shown as cash OUT in the cash
 *    book on the return date) or credit (taken off the customer's balance).
 */
class SaleReturnService
{
    /** sale_item_id => qty already returned, for one bill. */
    public static function returnedQty(int $saleId): array
    {
        return DB::table('sale_return_items as ri')
            ->join('sale_returns as r', 'r.id', '=', 'ri.sale_return_id')
            ->where('r.sale_id', $saleId)
            ->groupBy('ri.sale_item_id')
            ->selectRaw('ri.sale_item_id, SUM('.px('ri').'.qty) AS qty')
            ->pluck('qty', 'sale_item_id')->map(fn ($q) => (float) $q)->all();
    }

    public static function factor(Sale $sale): float
    {
        return (float) $sale->subtotal > 0 ? (float) $sale->total / (float) $sale->subtotal : 1.0;
    }

    /**
     * @param  array<int, float>  $qtys  sale_item_id => qty to return
     */
    public static function create(Sale $sale, array $qtys, string $refundMethod, ?string $reason, User $user): SaleReturn
    {
        $qtys = array_filter(array_map(fn ($q) => round((float) $q, 3), $qtys), fn ($q) => $q > 0);
        if (! $qtys) {
            throw ValidationException::withMessages(['items' => 'Enter the quantity to return for at least one item.']);
        }

        return DB::transaction(function () use ($sale, $qtys, $refundMethod, $reason, $user) {
            // Lock the bill so two returns of the same bill can't both pass the qty check.
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();
            if ($sale->status !== 'completed') {
                throw ValidationException::withMessages(['sale' => "Bill {$sale->bill_no} is void – nothing can be returned."]);
            }
            if ($refundMethod === 'credit' && ! $sale->customer_id) {
                throw ValidationException::withMessages(['refund_method' => 'Credit refund needs a bill with a customer. Use cash refund.']);
            }

            $items = DB::table('sale_items')->where('sale_id', $sale->id)->whereIn('id', array_keys($qtys))
                ->get(['id', 'product_id', 'name', 'unit', 'unit_factor', 'qty', 'unit_price', 'cost_price'])->keyBy('id');
            if ($items->count() !== count($qtys)) {
                throw ValidationException::withMessages(['items' => 'One or more items are not on this bill.']);
            }

            $done = self::returnedQty($sale->id);
            $lines = [];
            $deltas = [];
            foreach ($qtys as $itemId => $qty) {
                $it = $items[$itemId];
                $left = round((float) $it->qty - ($done[$itemId] ?? 0), 3);
                if ($qty > $left + 0.0001) {
                    throw ValidationException::withMessages(['items' => "{$it->name}: only ".qty($left).' can be returned.']);
                }
                $lines[] = [
                    'sale_item_id' => $it->id, 'product_id' => $it->product_id, 'unit' => $it->unit,
                    'unit_factor' => (float) $it->unit_factor, 'name' => $it->name, 'qty' => $qty,
                    'unit_price' => (float) $it->unit_price, 'cost_price' => (float) $it->cost_price,
                    'line_total' => round($qty * (float) $it->unit_price, 2),
                ];
                $deltas[$it->product_id] = ($deltas[$it->product_id] ?? 0) + $qty * (float) $it->unit_factor;
            }

            $subtotal = round(array_sum(array_column($lines, 'line_total')), 2);
            $refundedBefore = (float) DB::table('sale_returns')->where('sale_id', $sale->id)->sum('total');
            $total = min(round($subtotal * self::factor($sale), 2), round((float) $sale->total - $refundedBefore, 2));
            $total = max($total, 0);

            $branch = $sale->branch()->first(['id', 'code']);
            $ret = SaleReturn::create([
                'return_no' => DocNumber::next('return:'.$branch->id, $branch->code.'R'),
                'sale_id' => $sale->id,
                'branch_id' => $sale->branch_id,
                'user_id' => $user->id,
                'customer_id' => $sale->customer_id,
                'item_count' => count($lines),
                'subtotal' => $subtotal,
                'total' => $total,
                'cost_total' => round(array_sum(array_map(fn ($l) => $l['qty'] * $l['cost_price'], $lines)), 2),
                'refund_method' => $refundMethod,
                'reason' => $reason,
                'return_date' => now()->toDateString(),
            ]);

            DB::table('sale_return_items')->insert(array_map(fn ($l) => $l + ['sale_return_id' => $ret->id], $lines));

            StockService::apply($sale->branch_id, $deltas, 'return', 'sale_return', $ret->id, $user->id,
                "Return {$ret->return_no} ({$sale->bill_no})");

            if ($refundMethod === 'credit' && $total > 0) {
                DB::table('customers')->where('id', $sale->customer_id)->decrement('balance', $total);
            }

            return $ret;
        });
    }
}
