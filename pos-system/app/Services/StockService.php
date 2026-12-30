<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The ONLY place stock quantities change.
 *
 * - Rows are locked in product_id order (SELECT ... FOR UPDATE) so concurrent
 *   tills cannot oversell and cannot deadlock each other.
 * - All quantities are updated with ONE statement and all ledger rows are
 *   written with ONE bulk insert, regardless of how many lines a bill has.
 * - Must be called inside a DB transaction.
 */
class StockService
{
    /**
     * @param  array<int, float>  $deltas  product_id => signed qty change
     * @param  array<int, float|string>  $inventoryValues  product_id => total incoming inventory value
     * @return array<int, float> product_id => new balance
     */
    public static function apply(
        int $branchId,
        array $deltas,
        string $type,
        ?string $refType = null,
        ?int $refId = null,
        ?int $userId = null,
        ?string $note = null,
        bool $preventNegative = false,
        array $inventoryValues = [],
    ): array {
        $deltas = array_filter($deltas, fn ($q) => abs((float) $q) > 0.0000001);
        if (! $deltas) {
            return [];
        }
        ksort($deltas);
        $ids = array_keys($deltas);
        $now = now();
        foreach ($inventoryValues as $productId => $value) {
            if (! array_key_exists($productId, $deltas) || (float) $deltas[$productId] <= 0
                || ! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0) {
                throw new \LogicException('Inventory value must be non-negative and belong to a positive stock receipt.');
            }
        }
        $referenceCosts = DB::table('products')->whereIn('id', $ids)->pluck('cost_price', 'id');

        DB::table('product_stocks')->insertOrIgnore(array_map(
            fn ($id) => [
                'branch_id' => $branchId, 'product_id' => $id, 'qty' => 0,
                'unit_cost' => $referenceCosts[$id] ?? null, 'updated_at' => $now,
            ],
            $ids
        ));

        $current = DB::table('product_stocks')
            ->where('branch_id', $branchId)->whereIn('product_id', $ids)
            ->orderBy('product_id')->lockForUpdate()
            ->get(['product_id', 'qty', 'unit_cost'])->keyBy('product_id');

        $balances = [];
        $unitCosts = [];
        $short = [];
        foreach ($deltas as $pid => $delta) {
            $row = $current[$pid] ?? null;
            $currentQty = (float) ($row->qty ?? 0);
            $new = round($currentQty + (float) $delta, 3);
            if ($preventNegative && $delta < 0 && $new < 0) {
                $short[] = $pid;
            }
            $balances[$pid] = $new;

            $unitCost = $row?->unit_cost === null
                ? (float) ($referenceCosts[$pid] ?? 0)
                : (float) $row->unit_cost;
            if (array_key_exists($pid, $inventoryValues)) {
                $valuedQty = max($currentQty, 0);
                $incomingQty = (float) $delta;
                $newValuedQty = $valuedQty + $incomingQty;
                if ($newValuedQty > 0) {
                    $unitCost = (string) BigDecimal::of((string) $valuedQty)
                        ->multipliedBy((string) $unitCost)
                        ->plus((string) $inventoryValues[$pid])
                        ->dividedBy((string) $newValuedQty, 4, RoundingMode::HalfUp);
                }
            }
            $unitCosts[$pid] = $unitCost;
        }

        if ($short) {
            $names = DB::table('products')->whereIn('id', $short)->pluck('name')->implode(', ');
            throw ValidationException::withMessages(['stock' => "Not enough stock for: {$names}"]);
        }

        // Single UPDATE ... CASE for every line.
        $case = '';
        $bindings = [];
        foreach ($balances as $pid => $qty) {
            $case .= ' WHEN ? THEN ?';
            array_push($bindings, $pid, $qty);
        }
        $costCase = '';
        foreach ($unitCosts as $pid => $unitCost) {
            $costCase .= ' WHEN ? THEN ?';
            array_push($bindings, $pid, $unitCost);
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        DB::update(
            "UPDATE ".px('product_stocks')." SET qty = CASE product_id{$case} END,
                unit_cost = CASE product_id{$costCase} END, updated_at = ? WHERE branch_id = ? AND product_id IN ({$in})",
            array_merge($bindings, [$now, $branchId], $ids)
        );

        $rows = [];
        foreach ($deltas as $pid => $delta) {
            $rows[] = [
                'branch_id' => $branchId, 'product_id' => $pid, 'type' => $type,
                'qty' => $delta, 'balance_after' => $balances[$pid],
                'ref_type' => $refType, 'ref_id' => $refId, 'note' => $note,
                'user_id' => $userId, 'created_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }

        return $balances;
    }
}
