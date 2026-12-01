<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleService
{
    /**
     * Totals are always recomputed on the server from DB prices –
     * the browser only sends product ids, units and quantities.
     */
    public static function calculate(array $lines, string $discountType, float $discountValue, float $taxRate): array
    {
        $subtotal = 0.0;
        foreach ($lines as $l) {
            $subtotal += round($l['qty'] * $l['unit_price'], 2);
        }
        $subtotal = round($subtotal, 2);

        $discount = $discountType === 'percent'
            ? round($subtotal * min(max($discountValue, 0), 100) / 100, 2)
            : round(min(max($discountValue, 0), $subtotal), 2);

        $taxable = $subtotal - $discount;
        $tax = round($taxable * $taxRate / 100, 2);

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'total' => round($taxable + $tax, 2),
        ];
    }

    /**
     * Items: product_id, qty (in the chosen unit), unit_id (NULL = base unit).
     * Payment methods: cash | card | bank | credit | split (cash + card + bank, any rest
     * on the customer's account). Stock always moves in base units: qty x unit factor.
     */
    public static function checkout(array $data, User $user, Branch $branch): Sale
    {
        // Merge duplicate lines of the same product + unit.
        $qtys = [];
        $warranty = [];
        foreach ($data['items'] as $it) {
            $key = (int) $it['product_id'].':'.(int) ($it['unit_id'] ?? 0);
            $qtys[$key] = ($qtys[$key] ?? 0) + (float) $it['qty'];
            // Warranty period for the line (from - to); the first one given wins on a merge.
            if (! isset($warranty[$key]) && ! empty($it['warranty_from']) && ! empty($it['warranty_to'])) {
                $warranty[$key] = [$it['warranty_from'], $it['warranty_to']];
            }
        }
        $productIds = array_values(array_unique(array_map(fn ($k) => (int) explode(':', $k)[0], array_keys($qtys))));

        $products = DB::table('products')->whereIn('id', $productIds)
            ->where('is_active', true)
            ->get(['id', 'name', 'unit', 'sell_price', 'cost_price'])->keyBy('id');

        if ($products->count() !== count($productIds)) {
            throw ValidationException::withMessages(['items' => 'One or more products are no longer available.']);
        }
        $units = Units::load(array_map(fn ($k) => (int) explode(':', $k)[1], array_keys($qtys)));
        $costRule = Pricing::active();

        $lines = [];
        foreach ($qtys as $key => $qty) {
            [$pid, $unitId] = array_map('intval', explode(':', $key));
            $p = $products[$pid];
            $u = Units::resolve($p, $unitId, $units);
            $price = $u['sell_price'] ?? round((float) $p->sell_price * $u['factor'], 2);
            $lines[] = [
                'product_id' => $pid, 'unit' => $u['unit'], 'unit_factor' => $u['factor'],
                'name' => $p->name, 'qty' => round($qty, 3), 'unit_price' => $price,
                'cost_price' => $costRule ? Pricing::costFromSell($price) : round((float) $p->cost_price * $u['factor'], 2),
                'warranty_from' => $warranty[$key][0] ?? null,
                'warranty_to' => $warranty[$key][1] ?? null,
            ];
        }

        $taxRate = (float) Setting::val('tax_rate', 0);
        $discountType = $data['discount_type'] ?? 'amount';
        $t = self::calculate($lines, $discountType, (float) ($data['discount_value'] ?? 0), $taxRate);

        $method = $data['payment_method'];
        $customerId = $data['customer_id'] ?? null;
        $pay = self::payment($method, $t['total'], $data, $customerId);

        return DB::transaction(function () use ($lines, $t, $data, $discountType, $taxRate, $method, $customerId, $pay, $user, $branch) {
            $due = $pay['due'];
            if ($due > 0) {
                $c = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail(['id', 'balance', 'credit_limit']);
                if ($c->credit_limit > 0 && $c->balance + $due > $c->credit_limit) {
                    throw ValidationException::withMessages(['customer_id' => 'Credit limit exceeded. Outstanding: '.number_format($c->balance, 2)]);
                }
            }

            $now = now();
            $sale = Sale::create([
                'bill_no' => DocNumber::next('sale:'.$branch->id, $branch->code),
                'branch_id' => $branch->id,
                'user_id' => $user->id,
                'customer_id' => $customerId,
                'item_count' => count($lines),
                'subtotal' => $t['subtotal'],
                'discount_type' => $discountType,
                'discount_value' => (float) ($data['discount_value'] ?? 0),
                'discount_amount' => $t['discount_amount'],
                'tax_rate' => $taxRate,
                'tax_amount' => $t['tax_amount'],
                'total' => $t['total'],
                'cost_total' => round(array_sum(array_map(fn ($l) => $l['qty'] * $l['cost_price'], $lines)), 2),
                'payment_method' => $method,
                'paid_amount' => $pay['paid'],
                'change_amount' => $pay['change'],
                'cash_amount' => $pay['cash'],
                'card_amount' => $pay['card'],
                'bank_amount' => $pay['bank'],
                'status' => 'completed',
                'note' => $data['note'] ?? null,
                'sale_date' => $now->toDateString(),
            ]);

            DB::table('sale_items')->insert(array_map(fn ($l) => $l + [
                'sale_id' => $sale->id,
                'line_total' => round($l['qty'] * $l['unit_price'], 2),
            ], $lines));

            $deltas = [];
            foreach ($lines as $l) {
                $deltas[$l['product_id']] = ($deltas[$l['product_id']] ?? 0) - $l['qty'] * $l['unit_factor'];
            }
            StockService::apply(
                $branch->id, $deltas, 'sale', 'sale', $sale->id, $user->id, $sale->bill_no,
                preventNegative: ! Setting::val('allow_negative_stock'),
            );

            if ($due > 0) {
                DB::table('customers')->where('id', $customerId)->increment('balance', $due);
            }

            return $sale;
        });
    }

    /**
     * How a bill is paid.
     *  paid   - what the customer handed over (receipt "Paid")
     *  change - cash given back
     *  cash / card / bank - money kept, by method (cash book / bank book read these)
     *  due    - left on the customer's account
     *
     * @return array{paid: float, change: float, cash: float, card: float, bank: float, due: float}
     */
    public static function payment(string $method, float $total, array $data, ?int $customerId): array
    {
        $r = fn ($v) => round(max((float) $v, 0), 2);
        $tendered = $r($data['paid_amount'] ?? 0);

        switch ($method) {
            case 'cash':
                if ($tendered + 0.001 < $total) {
                    throw ValidationException::withMessages(['paid_amount' => 'Cash received is less than the total payable.']);
                }

                return ['paid' => $tendered, 'change' => round($tendered - $total, 2), 'cash' => $total, 'card' => 0, 'bank' => 0, 'due' => 0];

            case 'card':
            case 'bank':
                return ['paid' => $total, 'change' => 0, 'cash' => 0, 'card' => $method === 'card' ? $total : 0,
                    'bank' => $method === 'bank' ? $total : 0, 'due' => 0];

            case 'credit':
                if (! $customerId) {
                    throw ValidationException::withMessages(['customer_id' => 'Select a customer for a credit sale.']);
                }
                $cash = min($tendered, $total);

                return ['paid' => $cash, 'change' => 0, 'cash' => $cash, 'card' => 0, 'bank' => 0, 'due' => round($total - $cash, 2)];

            case 'split':
                $card = $r($data['card_amount'] ?? 0);
                $bank = $r($data['bank_amount'] ?? 0);
                if ($card + $bank > $total + 0.001) {
                    throw ValidationException::withMessages(['card_amount' => 'Card + bank is more than the bill total.']);
                }
                $cashNeeded = round($total - $card - $bank, 2);
                $cash = min($tendered, $cashNeeded);
                $due = round($cashNeeded - $cash, 2);
                if ($due > 0 && ! $customerId) {
                    throw ValidationException::withMessages(['paid_amount' => 'Payments are '.number_format($due, 2).' short. Select a customer to put the rest on account.']);
                }

                return ['paid' => round($tendered + $card + $bank, 2), 'change' => round(max($tendered - $cashNeeded, 0), 2),
                    'cash' => $cash, 'card' => $card, 'bank' => $bank, 'due' => $due];
        }

        throw ValidationException::withMessages(['payment_method' => 'Unknown payment method.']);
    }

    public static function void(Sale $sale, User $user): void
    {
        if ($sale->status === 'void') {
            return;
        }

        DB::transaction(function () use ($sale, $user) {
            $sale = Sale::query()->whereKey($sale->id)->lockForUpdate()->first();
            if ($sale->status === 'void') {
                return;
            }
            // Returned items are already back in stock / refunded – voiding would do it twice.
            if (DB::table('sale_returns')->where('sale_id', $sale->id)->exists()) {
                throw ValidationException::withMessages(['sale' => "Bill {$sale->bill_no} has sales returns and can't be voided. Return the remaining items instead."]);
            }

            $deltas = DB::table('sale_items')->where('sale_id', $sale->id)
                ->selectRaw('product_id, SUM(qty * unit_factor) AS qty')->groupBy('product_id')
                ->pluck('qty', 'product_id')->map(fn ($q) => (float) $q)->all();

            StockService::apply($sale->branch_id, $deltas, 'void', 'sale', $sale->id, $user->id, 'Void '.$sale->bill_no);

            $due = round($sale->total - $sale->cash_amount - $sale->card_amount - $sale->bank_amount, 2);
            if ($sale->customer_id && $due > 0) {
                DB::table('customers')->where('id', $sale->customer_id)->decrement('balance', $due);
            }

            $sale->update(['status' => 'void']);
        });
    }
}
