<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Purchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    /**
     * Records a GRN / purchase (supplier invoice):
     *  - lines may be in any unit of the product (Bundle, Box ...); stock is added in the
     *    base unit (qty x factor) and the base cost is unit cost / factor
     *  - received against a purchase order: the PO lines' received qty go up (partial GRN)
     *  - cost price: selling price - X% when that rule is on, else weighted average cost
     *  - optional new selling price, supplier balance for the unpaid part
     */
    public static function create(array $data, User $user, Branch $branch): Purchase
    {
        return DB::transaction(function () use ($data, $user, $branch) {
            $productIds = array_map(fn ($it) => (int) $it['product_id'], $data['items']);
            $products = DB::table('products')->whereIn('id', $productIds)->lockForUpdate()
                ->get(['id', 'name', 'unit', 'cost_price', 'sell_price'])->keyBy('id');
            $units = Units::load(array_map(fn ($it) => (int) ($it['unit_id'] ?? 0), $data['items']));

            $po = null;
            $poItems = collect();
            if (! empty($data['purchase_order_id'])) {
                $po = DB::table('purchase_orders')->where('id', $data['purchase_order_id'])->lockForUpdate()->first();
                if (! $po || (int) $po->supplier_id !== (int) $data['supplier_id'] || in_array($po->status, ['received', 'cancelled'], true)) {
                    throw ValidationException::withMessages(['purchase_order_id' => 'That purchase order is closed or belongs to another supplier.']);
                }
                $poItems = DB::table('purchase_order_items')->where('purchase_order_id', $po->id)->get()->keyBy('id');
            }

            $lines = [];
            $subtotal = 0.0;
            foreach ($data['items'] as $it) {
                $p = $products[(int) $it['product_id']];
                $u = Units::resolve($p, (int) ($it['unit_id'] ?? 0), $units);
                $qty = round((float) $it['qty'], 3);
                $cost = round((float) $it['unit_cost'], 2);
                $line = round($qty * $cost, 2);
                $subtotal += $line;
                $poItemId = ! empty($it['purchase_order_item_id']) ? (int) $it['purchase_order_item_id'] : null;
                if ($poItemId && ! isset($poItems[$poItemId])) {
                    throw ValidationException::withMessages(['items' => 'A line does not belong to the purchase order.']);
                }
                $lines[] = [
                    'product_id' => $p->id, 'unit' => $u['unit'], 'unit_factor' => $u['factor'], 'qty' => $qty,
                    'unit_cost' => $cost, 'line_total' => $line, 'purchase_order_item_id' => $poItemId,
                    'sell_price' => isset($it['sell_price']) && $it['sell_price'] !== '' ? round((float) $it['sell_price'], 2) : null,
                ];
            }
            $subtotal = round($subtotal, 2);
            $discount = round(min((float) ($data['discount'] ?? 0), $subtotal), 2);
            $total = round($subtotal - $discount, 2);
            $paid = round(min((float) ($data['paid'] ?? 0), $total), 2);

            $purchase = Purchase::create([
                'ref_no' => DocNumber::next('purchase:'.$branch->id, 'GRN-'.$branch->code),
                'supplier_id' => $data['supplier_id'],
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'purchase_order_id' => $po?->id,
                'purchase_date' => $data['purchase_date'],
                'invoice_no' => $data['invoice_no'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'paid' => $paid,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'bank_account_id' => in_array($data['payment_method'] ?? 'cash', ['bank', 'cheque', 'card'], true) ? ($data['bank_account_id'] ?? null) : null,
                'settled' => $paid,
                'note' => $data['note'] ?? null,
            ]);

            DB::table('purchase_items')->insert(array_map(fn ($l) => [
                'purchase_id' => $purchase->id, 'purchase_order_item_id' => $l['purchase_order_item_id'],
                'product_id' => $l['product_id'], 'unit' => $l['unit'], 'unit_factor' => $l['unit_factor'],
                'qty' => $l['qty'], 'unit_cost' => $l['unit_cost'], 'line_total' => $l['line_total'],
            ], $lines));

            // Weighted average cost uses stock across all branches, read before the stock update.
            $onHand = DB::table('product_stocks')->whereIn('product_id', $productIds)
                ->groupBy('product_id')->selectRaw('product_id, SUM(qty) AS q')->pluck('q', 'product_id');
            $costRule = Pricing::active();
            // Discount is spread over the lines so stock is valued at what was really paid.
            $discFactor = $subtotal > 0 ? $total / $subtotal : 1;

            $deltas = [];
            foreach ($lines as $l) {
                $pid = $l['product_id'];
                $baseQty = round($l['qty'] * $l['unit_factor'], 3);
                $baseCost = $l['unit_factor'] > 0 ? $l['unit_cost'] / $l['unit_factor'] * $discFactor : $l['unit_cost'];
                $deltas[$pid] = ($deltas[$pid] ?? 0) + $baseQty;

                $upd = ['updated_at' => now()];
                if ($l['sell_price'] !== null) {
                    $upd['sell_price'] = $l['sell_price'];
                    $products[$pid]->sell_price = $l['sell_price'];
                }
                if ($costRule) {
                    $upd['cost_price'] = Pricing::costFromSell((float) $products[$pid]->sell_price);
                } else {
                    $oldQty = max((float) ($onHand[$pid] ?? 0), 0);
                    $oldCost = (float) $products[$pid]->cost_price;
                    $upd['cost_price'] = $oldQty + $baseQty > 0
                        ? round(($oldQty * $oldCost + $baseQty * $baseCost) / ($oldQty + $baseQty), 2)
                        : round($baseCost, 2);
                    $onHand[$pid] = $oldQty + $baseQty;
                    $products[$pid]->cost_price = $upd['cost_price'];
                }
                DB::table('products')->where('id', $pid)->update($upd);

                if ($l['purchase_order_item_id']) {
                    $poi = $poItems[$l['purchase_order_item_id']];
                    $inPoUnit = (float) $poi->unit_factor > 0 ? $baseQty / (float) $poi->unit_factor : $l['qty'];
                    DB::table('purchase_order_items')->where('id', $poi->id)->increment('received_qty', round($inPoUnit, 3));
                }
            }

            StockService::apply($branch->id, $deltas, 'purchase', 'purchase', $purchase->id, $user->id, $purchase->ref_no);

            if ($total - $paid > 0) {
                DB::table('suppliers')->where('id', $data['supplier_id'])->increment('balance', round($total - $paid, 2));
            }
            if ($po) {
                self::refreshOrderStatus($po->id, ! empty($data['close_po']));
            }

            return $purchase;
        });
    }

    /** open -> partial -> received, from the received quantities. $close ends a PO short-shipped. */
    public static function refreshOrderStatus(int $poId, bool $close = false): void
    {
        $agg = DB::table('purchase_order_items')->where('purchase_order_id', $poId)
            ->selectRaw('SUM(received_qty) AS rec, SUM(CASE WHEN received_qty + 0.0005 < qty THEN 1 ELSE 0 END) AS open_lines')->first();
        $status = ((int) $agg->open_lines === 0 || $close) ? 'received' : ((float) $agg->rec > 0 ? 'partial' : 'open');
        DB::table('purchase_orders')->where('id', $poId)->update(['status' => $status, 'updated_at' => now()]);
    }

    /**
     * Allocate a payment / return credit to a supplier's invoices: the chosen invoice
     * first, then the oldest unpaid ones. Raises purchases.settled; whatever is left
     * over stays as an advance on the supplier's balance.
     */
    public static function allocate(int $supplierId, float $amount, ?int $purchaseId = null): void
    {
        $left = round($amount, 2);
        $q = DB::table('purchases')->where('supplier_id', $supplierId)->whereColumn('settled', '<', 'total')->lockForUpdate();
        $rows = $q->orderByRaw('id = ? DESC', [(int) $purchaseId])->orderBy('purchase_date')->orderBy('id')->get(['id', 'total', 'settled']);
        foreach ($rows as $p) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, round((float) $p->total - (float) $p->settled, 2));
            DB::table('purchases')->where('id', $p->id)->update(['settled' => round((float) $p->settled + $take, 2)]);
            $left = round($left - $take, 2);
        }
    }
}
