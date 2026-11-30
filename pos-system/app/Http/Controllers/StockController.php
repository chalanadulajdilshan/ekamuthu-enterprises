<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Damage;
use App\Services\DocNumber;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Stock control: adjustment history, damaged stock write-offs and stock valuation.
 * (Adjustments are made from Inventory; alerts are the Out of Stock / Re-order report.)
 */
class StockController extends Controller
{
    /** Reasons offered for a manual adjustment (stored in the movement note). */
    public const ADJUST_REASONS = ['Stock count', 'Found / extra', 'Lost / missing', 'Data entry correction', 'Used in shop', 'Opening balance', 'Other'];

    private function range(Request $request, string $defaultFrom = 'month'): array
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    // ------------------------------------------------------------------ adjustments
    public function adjustments(Request $request)
    {
        $range = $this->range($request);
        $branchId = app('currentBranch')->id;

        $q = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.branch_id', $branchId)->where('m.type', 'adjust')
            ->whereBetween('m.created_at', [$range[0].' 00:00:00', $range[1].' 23:59:59']);
        if ($term = trim((string) $request->q)) {
            $q->where(fn ($w) => $w->where('p.name', 'like', "%{$term}%")->orWhere('p.code', 'like', "{$term}%")->orWhere('m.note', 'like', "%{$term}%"));
        }

        $sum = (clone $q)->selectRaw(strtr('COALESCE(SUM(CASE WHEN {m}.qty > 0 THEN {m}.qty * {p}.cost_price END), 0) AS plus,
            COALESCE(SUM(CASE WHEN {m}.qty < 0 THEN -{m}.qty * {p}.cost_price END), 0) AS minus, COUNT(*) AS n', ['{m}' => px('m'), '{p}' => px('p')]))->first();

        return view('stock.adjustments', [
            'range' => $range,
            'sum' => $sum,
            'rows' => $q->orderByDesc('m.id')
                ->select('m.id', 'm.created_at', 'm.qty', 'm.balance_after', 'm.note', 'p.id as product_id', 'p.code', 'p.name', 'p.unit', 'p.cost_price', 'u.name as user_name')
                ->paginate(30)->withQueryString(),
            'reasons' => self::ADJUST_REASONS,
        ]);
    }

    // ------------------------------------------------------------------ damaged stock
    public function damages(Request $request)
    {
        $range = $this->range($request);
        $branchId = app('currentBranch')->id;

        $q = DB::table('damages as d')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('d.branch_id', $branchId)->whereBetween('d.damage_date', $range);
        if ($request->filled('reason')) {
            $q->where('d.reason', $request->reason);
        }

        return view('stock.damages', [
            'range' => $range,
            'total' => (float) (clone $q)->sum('d.total_cost'),
            'byReason' => (clone $q)->groupBy('d.reason')->selectRaw('d.reason, COUNT(*) AS n, SUM('.px('d').'.total_cost) AS cost')->pluck('cost', 'reason'),
            'rows' => $q->orderByDesc('d.id')
                ->select('d.*', 'p.code', 'p.name', 'p.unit', 'u.name as user_name')
                ->paginate(30)->withQueryString(),
            'reasons' => Damage::REASONS,
        ]);
    }

    public function storeDamage(Request $request)
    {
        $data = $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|numeric|gt:0|max:999999',
            'reason' => 'required|in:'.implode(',', array_keys(Damage::REASONS)),
            'damage_date' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:200',
        ]);
        $branch = app('currentBranch');

        $damage = DB::transaction(function () use ($data, $branch, $request) {
            $cost = (float) DB::table('products')->where('id', $data['product_id'])->value('cost_price');
            $qty = round((float) $data['qty'], 3);
            $damage = Damage::create([
                'ref_no' => DocNumber::next('damage:'.$branch->id, 'DMG-'.$branch->code),
                'branch_id' => $branch->id,
                'product_id' => $data['product_id'],
                'user_id' => $request->user()->id,
                'damage_date' => $data['damage_date'],
                'qty' => $qty,
                'unit_cost' => $cost,
                'total_cost' => round($qty * $cost, 2),
                'reason' => $data['reason'],
                'note' => $data['note'] ?? null,
            ]);
            StockService::apply($branch->id, [(int) $data['product_id'] => -$qty], 'damage', 'damage', $damage->id,
                $request->user()->id, $damage->ref_no.' '.Damage::REASONS[$data['reason']].(! empty($data['note']) ? ' - '.$data['note'] : ''),
                preventNegative: true);

            return $damage;
        });

        return back()->with('ok', "{$damage->ref_no}: ".qty($damage->qty).' written off as damaged ('.money($damage->total_cost).' at cost).');
    }

    // ------------------------------------------------------------------ valuation
    /**
     * Stock value now, at cost and at selling price, by category and item.
     * branch=all values the stock of every branch together.
     */
    public function valuation(Request $request)
    {
        $all = $request->input('branch') === 'all';
        $branchId = app('currentBranch')->id;

        $stock = DB::table('product_stocks')->when(! $all, fn ($q) => $q->where('branch_id', $branchId))
            ->groupBy('product_id')->selectRaw('product_id, SUM(qty) AS qty');

        $base = DB::table('products as p')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->joinSub($stock, 's', 's.product_id', '=', 'p.id')
            ->where('s.qty', '>', 0);
        if ($request->filled('category')) {
            $base->where('p.category_id', (int) $request->category);
        }
        $vals = strtr('SUM({s}.qty * {p}.cost_price) AS cost_value, SUM({s}.qty * {p}.sell_price) AS retail_value, COUNT(*) AS items', ['{s}' => px('s'), '{p}' => px('p')]);

        $byCategory = (clone $base)->groupBy('c.id', 'c.name')->orderBy('c.name')
            ->selectRaw('c.id, c.name, '.$vals)->get();
        $totals = (clone $base)->selectRaw($vals)->first();

        $sort = in_array($request->input('sort'), ['name', 'qty', 'cost_value', 'retail_value'], true) ? $request->input('sort') : 'cost_value';
        $items = (clone $base)
            ->select('p.id', 'p.code', 'p.name', 'p.unit', 'p.cost_price', 'p.sell_price', 'c.name as category', 's.qty',
                DB::raw(px('s').'.qty * '.px('p').'.cost_price AS cost_value'), DB::raw(px('s').'.qty * '.px('p').'.sell_price AS retail_value'))
            ->orderBy($sort, $sort === 'name' ? 'asc' : 'desc');

        if ($request->input('export') === 'csv') {
            return response()->streamDownload(function () use ($items) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Code', 'Item', 'Category', 'Qty', 'Unit', 'Cost', 'Selling', 'Value at cost', 'Value at selling']);
                foreach ($items->cursor() as $r) {
                    fputcsv($out, [$r->code, $r->name, $r->category, qty($r->qty), $r->unit, $r->cost_price, $r->sell_price, round($r->cost_value, 2), round($r->retail_value, 2)]);
                }
                fclose($out);
            }, 'stock-valuation-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
        }

        return view('stock.valuation', [
            'all' => $all,
            'byCategory' => $byCategory,
            'totals' => $totals,
            'items' => $items->paginate(50)->withQueryString(),
            'sort' => $sort,
            'categories' => Category::activeCached(),
        ]);
    }

    /** Low / out of stock counts for the alert bell (cached 60 s per branch). */
    public static function alertCounts(int $branchId): object
    {
        return cache()->remember("stock.alerts.{$branchId}", 60, fn () => DB::table('products as p')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'p.id')->where('s.branch_id', '=', $branchId))
            ->where('p.is_active', true)
            ->selectRaw(strtr('COALESCE(SUM(COALESCE({s}.qty, 0) <= 0), 0) AS out_count,
                COALESCE(SUM(COALESCE({s}.qty, 0) > 0 AND COALESCE({s}.qty, 0) <= {p}.reorder_level), 0) AS low_count', ['{s}' => px('s'), '{p}' => px('p')]))
            ->first());
    }
}
