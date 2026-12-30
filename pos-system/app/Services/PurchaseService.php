<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Purchase;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseService
{
    public static function hasSupplierInvoice(int $branchId, int $supplierId, string $invoiceNo): bool
    {
        return $invoiceNo !== '' && DB::table('purchases')
            ->where('branch_id', $branchId)
            ->where('supplier_id', $supplierId)
            ->whereRaw('LOWER(TRIM(invoice_no)) = ?', [mb_strtolower($invoiceNo)])
            ->exists();
    }

    /**
     * Records a GRN / purchase (supplier invoice):
     *  - lines may be in any unit of the product (Bundle, Box ...); stock is added in the
     *    base unit (qty x factor) and the base cost is unit cost / factor
     *  - received against a purchase order: the PO lines' received qty go up (partial GRN)
     *  - inventory cost: weighted average of the net receipt cost; reference cost follows the configured pricing rule
     *  - optional new selling price, supplier balance for the unpaid part
     */
    public static function create(array $data, User $user, Branch $branch): Purchase
    {
        return DB::transaction(function () use ($data, $user, $branch) {
            DB::table('branches')->where('id', $branch->id)->lockForUpdate()->first(['id']);
            DB::table('suppliers')->where('id', (int) $data['supplier_id'])->lockForUpdate()->first(['id']);
            $invoiceNo = trim((string) ($data['invoice_no'] ?? ''));
            if (self::hasSupplierInvoice($branch->id, (int) $data['supplier_id'], $invoiceNo)) {
                throw ValidationException::withMessages([
                    'invoice_no' => 'A GRN with this supplier invoice number already exists in this branch.',
                ]);
            }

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
            $subtotalCents = 0;
            foreach ($data['items'] as $it) {
                $p = $products[(int) $it['product_id']];
                $u = Units::resolve($p, (int) ($it['unit_id'] ?? 0), $units);
                if (isset($data['invoice_transfer'])
                    && ($data['reviewed_units'][count($lines)] ?? null) !== [$u['unit'], (float) $u['factor']]) {
                    throw ValidationException::withMessages(['items' => 'The purchase unit or conversion changed. Review the invoice again.']);
                }
                $qty = round((float) $it['qty'], 3);
                if ($qty <= 0) {
                    throw ValidationException::withMessages(['items' => 'Each quantity must remain positive when rounded to three decimals.']);
                }
                // Match the scanner: extend a four-decimal rate, round the final line once.
                $cost = BigDecimal::of((string) $it['unit_cost'])->toScale(4, RoundingMode::HalfUp);
                $extended = $cost->multipliedBy((string) $qty)->toScale(2, RoundingMode::HalfUp);
                $cost = (string) $cost;
                $line = (string) $extended;
                $subtotalCents += $extended->getUnscaledValue()->toInt();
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
            $subtotal = $subtotalCents / 100;
            $discountCents = min((int) round((float) ($data['discount'] ?? 0) * 100), $subtotalCents);
            $discount = $discountCents / 100;
            $totalCents = $subtotalCents - $discountCents;
            $total = $totalCents / 100;
            $paymentMethod = $data['payment_method'] ?? 'cash';
            if (isset($data['invoice_transfer'])) {
                if (($data['reviewed_total_cents'] ?? null) !== $totalCents
                    || (int) round(($data['discount'] ?? 0) * 100) > $subtotalCents) {
                    throw ValidationException::withMessages(['items' => 'The GRN total or discount differs from the review. Review the invoice again.']);
                }
                $entered = $data['paid'] ?? null;
                if ($paymentMethod === 'credit' ? (float) $entered !== 0.0
                    : ($entered === null || (float) $entered > $total)) {
                    throw ValidationException::withMessages([
                        'paid' => 'Verify the amount paid against the GRN total. Credit purchases must have zero paid.',
                    ]);
                }
            }
            $paidCents = $paymentMethod === 'credit' ? 0 : min((int) round((float) ($data['paid'] ?? 0) * 100), $totalCents);
            $paid = $paidCents / 100;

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
                'payment_method' => $paymentMethod,
                'bank_account_id' => in_array($paymentMethod, ['bank', 'cheque', 'card'], true) ? ($data['bank_account_id'] ?? null) : null,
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
            $remainingValue = BigDecimal::of((string) $total);
            $remainingGross = BigDecimal::of((string) $subtotal);

            $deltas = [];
            $inventoryValues = [];
            foreach ($lines as $l) {
                $pid = $l['product_id'];
                $baseQty = round($l['qty'] * $l['unit_factor'], 3);
                if ($baseQty <= 0) {
                    throw ValidationException::withMessages(['items' => 'Received base quantity rounds to zero.']);
                }
                $receiptValue = $remainingGross->isZero() ? BigDecimal::zero()
                    : $remainingValue->multipliedBy($l['line_total'])->dividedBy($remainingGross, 2, RoundingMode::HalfUp);
                $remainingValue = $remainingValue->minus($receiptValue);
                $remainingGross = $remainingGross->minus($l['line_total']);
                $deltas[$pid] = ($deltas[$pid] ?? 0) + $baseQty;
                $inventoryValues[$pid] = (string) $receiptValue->plus($inventoryValues[$pid] ?? 0);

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
                    $upd['cost_price'] = (string) BigDecimal::of((string) $oldQty)->multipliedBy((string) $oldCost)
                        ->plus($receiptValue)->dividedBy((string) ($oldQty + $baseQty), 2, RoundingMode::HalfUp);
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

            StockService::apply($branch->id, $deltas, 'purchase', 'purchase', $purchase->id, $user->id,
                $purchase->ref_no, inventoryValues: $inventoryValues);

            if ($totalCents > $paidCents) {
                DB::table('suppliers')->where('id', $data['supplier_id'])->increment('balance', ($totalCents - $paidCents) / 100);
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
