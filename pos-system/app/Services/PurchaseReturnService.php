<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\PurchaseReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Goods sent back to a supplier.
 *  - stock goes out in base units (qty x unit factor), never below zero
 *  - refund 'credit': we owe the supplier less (balance down, allocated to the invoice
 *    returned against, then the oldest unpaid ones)
 *  - refund 'cash': the supplier paid us back in cash (cash book IN)
 */
class PurchaseReturnService
{
    public static function create(array $data, User $user, Branch $branch): PurchaseReturn
    {
        return DB::transaction(function () use ($data, $user, $branch) {
            $productIds = array_map(fn ($it) => (int) $it['product_id'], $data['items']);
            $products = DB::table('products')->whereIn('id', $productIds)->get(['id', 'name', 'unit'])->keyBy('id');
            $units = Units::load(array_map(fn ($it) => (int) ($it['unit_id'] ?? 0), $data['items']));

            if (! empty($data['purchase_id'])) {
                $ok = DB::table('purchases')->where('id', $data['purchase_id'])->where('supplier_id', $data['supplier_id'])->exists();
                if (! $ok) {
                    throw ValidationException::withMessages(['purchase_id' => 'That GRN is not from this supplier.']);
                }
            }

            $lines = [];
            $deltas = [];
            foreach ($data['items'] as $it) {
                $p = $products[(int) $it['product_id']];
                $u = Units::resolve($p, (int) ($it['unit_id'] ?? 0), $units);
                $qty = round((float) $it['qty'], 3);
                $cost = round((float) $it['unit_cost'], 2);
                $lines[] = [
                    'product_id' => $p->id, 'unit' => $u['unit'], 'unit_factor' => $u['factor'],
                    'qty' => $qty, 'unit_cost' => $cost, 'line_total' => round($qty * $cost, 2),
                ];
                $deltas[$p->id] = ($deltas[$p->id] ?? 0) - $qty * $u['factor'];
            }
            $total = round(array_sum(array_column($lines, 'line_total')), 2);

            $ret = PurchaseReturn::create([
                'return_no' => DocNumber::next('preturn:'.$branch->id, 'PR-'.$branch->code),
                'supplier_id' => $data['supplier_id'],
                'purchase_id' => $data['purchase_id'] ?? null,
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'return_date' => $data['return_date'],
                'total' => $total,
                'refund_method' => $data['refund_method'],
                'reason' => $data['reason'] ?? null,
            ]);
            DB::table('purchase_return_items')->insert(array_map(fn ($l) => $l + ['purchase_return_id' => $ret->id], $lines));

            StockService::apply($branch->id, $deltas, 'preturn', 'purchase_return', $ret->id, $user->id,
                "Purchase return {$ret->return_no}", preventNegative: true);

            if ($data['refund_method'] === 'credit') {
                DB::table('suppliers')->where('id', $data['supplier_id'])->decrement('balance', $total);
                PurchaseService::allocate((int) $data['supplier_id'], $total, $data['purchase_id'] ?? null);
            }

            return $ret;
        });
    }
}
