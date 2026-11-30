<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\ProductSearch;
use App\Services\SaleService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * All report queries filter on sales(branch_id, status, sale_date) – a range scan
 * on an index – and aggregate in SQL, so they stay fast with millions of bills.
 */
class ReportController extends Controller
{
    private function range(Request $request): array
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    private function base(array $range)
    {
        return DB::table('sales')
            ->where('branch_id', app('currentBranch')->id)
            ->where('status', 'completed')
            ->whereBetween('sale_date', $range);
    }

    public function sales(Request $request)
    {
        $range = $this->range($request);

        $summary = $this->base($range)->selectRaw('COUNT(*) AS bills, COALESCE(SUM(subtotal),0) AS gross,
            COALESCE(SUM(discount_amount),0) AS discount, COALESCE(SUM(tax_amount),0) AS tax,
            COALESCE(SUM(total),0) AS net, COALESCE(SUM(cost_total),0) AS cost')->first();

        $byMethod = $this->base($range)->groupBy('payment_method')
            ->selectRaw('payment_method, COUNT(*) AS bills, SUM(total) AS total')->get();

        $daily = $this->base($range)->groupBy('sale_date')->orderBy('sale_date')
            ->selectRaw('sale_date, COUNT(*) AS bills, SUM(total) AS total, SUM(total - tax_amount - cost_total) AS profit')->get();

        // Sales returns made in the period (by return date). tax = the bill's tax share of the refund.
        $returns = DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.branch_id', app('currentBranch')->id)->whereBetween('r.return_date', $range)
            ->selectRaw(strtr('COUNT(*) AS n, COALESCE(SUM({r}.total), 0) AS total, COALESCE(SUM({r}.cost_total), 0) AS cost,
                COALESCE(SUM(CASE WHEN {s}.total > 0 THEN {r}.total * {s}.tax_amount / {s}.total ELSE 0 END), 0) AS tax',
                ['{r}' => px('r'), '{s}' => px('s')]))->first();

        return view('reports.sales', compact('range', 'summary', 'byMethod', 'daily', 'returns'));
    }

    public function bills(Request $request)
    {
        $range = $this->range($request);
        $q = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.branch_id', app('currentBranch')->id)
            ->whereBetween('s.sale_date', $range)
            ->select('s.id', 's.bill_no', 's.created_at', 's.item_count', 's.total', 's.payment_method', 's.status',
                'c.name as customer', 'u.name as cashier');

        if ($request->filled('status')) {
            $q->where('s.status', $request->status);
        }
        if ($request->filled('method')) { // input() – $request->method is the HTTP verb helper
            $q->where('s.payment_method', $request->input('method'));
        }
        if ($term = trim((string) $request->q)) {
            $q->where('s.bill_no', 'like', '%'.addcslashes($term, '%_').'%');
        }

        return view('reports.bills', ['range' => $range, 'bills' => $q->orderByDesc('s.id')->paginate(30)->withQueryString()]);
    }

    public function showBill(Sale $sale)
    {
        $sale->load(['items', 'customer:id,name,phone', 'user:id,name', 'returns']);

        return view('reports.bill', compact('sale'));
    }

    public function voidBill(Request $request, Sale $sale)
    {
        abort_unless($request->user()->isAdmin(), 403);
        SaleService::void($sale, $request->user());

        return back()->with('ok', "Bill {$sale->bill_no} voided and stock returned.");
    }

    public function products(Request $request)
    {
        $range = $this->range($request);
        $sort = $request->input('sort') === 'profit' ? 'profit' : ($request->input('sort') === 'qty' ? 'qty' : 'revenue');

        $rows = DB::table('sale_items as i')
            ->joinSub($this->base($range)->select('id'), 's', 's.id', '=', 'i.sale_id')
            ->groupBy('i.product_id', 'i.name')
            ->selectRaw(str_replace('{i}', px('i'), '{i}.product_id, {i}.name, SUM({i}.qty * {i}.unit_factor) AS qty, SUM({i}.line_total) AS revenue,
                SUM({i}.line_total - {i}.qty * {i}.cost_price) AS profit'))
            ->orderByDesc($sort)
            ->paginate(30)->withQueryString();

        return view('reports.products', compact('range', 'rows', 'sort'));
    }

    /**
     * Out of stock / re-order report for the current branch.
     *  - show=out  : stock <= 0 (default)
     *  - show=low  : stock <= re-order level (includes out of stock)
     * Products with no product_stocks row count as 0 stock. Sales in the last 30 days
     * come from one range scan on sales_report_idx; last sold / last supplier are
     * read only for the rows on the page (or per chunk for the CSV export).
     */
    public function outOfStock(Request $request)
    {
        $branchId = app('currentBranch')->id;
        $show = $request->input('show') === 'low' ? 'low' : 'out';
        $sort = in_array($request->input('sort'), ['name', 'category', 'stock'], true) ? $request->input('sort') : 'demand';
        $since = now()->subDays(29)->toDateString();
        $stockSql = 'COALESCE('.px('s').'.qty, 0)';

        $sold30 = DB::table('sale_items as i')
            ->join('sales as sa', 'sa.id', '=', 'i.sale_id')
            ->where('sa.branch_id', $branchId)->where('sa.status', 'completed')->where('sa.sale_date', '>=', $since)
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, SUM('.px('i').'.qty * '.px('i').'.unit_factor) AS qty');

        $base = DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'products.id')->where('s.branch_id', '=', $branchId))
            ->where('products.is_active', true);
        if ($request->filled('category')) {
            $base->where('products.category_id', (int) $request->input('category'));
        }
        ProductSearch::apply($base, (string) $request->input('q', ''));

        // Counters for the header cards, before the out/low filter is applied.
        $counts = (clone $base)->selectRaw(
            "SUM($stockSql <= 0) AS out_count, SUM($stockSql > 0 AND $stockSql <= ".px('products').'.reorder_level) AS low_count'
        )->first();

        $q = (clone $base)
            ->leftJoinSub($sold30, 'd', 'd.product_id', '=', 'products.id')
            ->select('products.id', 'products.code', 'products.barcode', 'products.name', 'products.unit',
                'products.cost_price', 'products.reorder_level', 'c.name as category',
                DB::raw("$stockSql AS stock"), DB::raw('COALESCE('.px('d').'.qty, 0) AS sold_30'));

        $show === 'out'
            ? $q->whereRaw("$stockSql <= 0")
            : $q->whereRaw("$stockSql <= ".px('products').'.reorder_level');

        match ($sort) {
            'name' => $q->orderBy('products.name'),
            'category' => $q->orderBy('c.name')->orderBy('products.name'),
            'stock' => $q->orderByRaw($stockSql)->orderBy('products.name'),
            default => $q->orderByDesc('sold_30')->orderBy('products.name'),
        };
        $q->orderBy('products.id');

        if ($request->input('export') === 'csv') {
            return $this->outOfStockCsv($q, $branchId, $show);
        }

        $rows = $q->paginate(50)->withQueryString();
        $this->enrichStockRows($rows->getCollection(), $branchId);

        return view('reports.out-of-stock', [
            'rows' => $rows, 'show' => $show, 'sort' => $sort, 'counts' => $counts,
            'categories' => \App\Models\Category::activeCached(),
        ]);
    }

    /**
     * Item-wise stock movement for a period (current branch).
     *
     * Per item: opening stock, IN (purchases / stock-in / opening / void + sales returns / + adjustments),
     * OUT (sales / - adjustments), closing stock, last movement date and how many days it has
     * been idle. Ledger ids grow with time, so the period is turned into an id window with two
     * backwards walks on the (branch_id, id) index and everything is aggregated in ONE range
     * scan: closing = current stock - movements after the period, opening = closing - net.
     *
     *  - show=all | moved (any movement) | in | out | none (no movement = dead stock)
     *  - sort=out (most out first, default) | in | closing | name
     */
    public function stockMovement(Request $request)
    {
        $branchId = app('currentBranch')->id;
        $range = $this->range($request);
        if (! $request->filled('from') && ! $request->filled('to')) {
            $range = [now()->subDays(29)->toDateString(), now()->toDateString()];
        }
        $days = (int) Carbon::parse($range[0])->diffInDays(Carbon::parse($range[1])) + 1;
        $show = in_array($request->input('show'), ['moved', 'in', 'out', 'none'], true) ? $request->input('show') : 'all';
        $sort = in_array($request->input('sort'), ['in', 'closing', 'name'], true) ? $request->input('sort') : 'out';

        $lastIdBefore = fn (string $before) => (int) DB::table('stock_movements')->where('branch_id', $branchId)
            ->where('created_at', '<', $before)->orderByDesc('id')->limit(1)->value('id');
        $startId = $lastIdBefore($range[0].' 00:00:00');
        $endId = $lastIdBefore(Carbon::parse($range[1])->addDay()->toDateString().' 00:00:00');

        $m = px('stock_movements');
        $agg = DB::table('stock_movements')
            ->where('branch_id', $branchId)->where('id', '>', $startId)
            ->groupBy('product_id')
            ->selectRaw("product_id,
                SUM($m.id <= ?) AS moves,
                SUM(CASE WHEN $m.id <= ? AND $m.qty > 0 THEN $m.qty ELSE 0 END) AS in_qty,
                SUM(CASE WHEN $m.id <= ? AND $m.qty < 0 THEN -$m.qty ELSE 0 END) AS out_qty,
                SUM(CASE WHEN $m.id <= ? AND $m.type IN ('purchase','stock_in','opening') THEN $m.qty ELSE 0 END) AS purchase_in,
                SUM(CASE WHEN $m.id <= ? AND $m.type IN ('void','return') THEN $m.qty ELSE 0 END) AS return_in,
                SUM(CASE WHEN $m.id <= ? AND $m.type = 'sale' THEN -$m.qty ELSE 0 END) AS sale_out,
                SUM(CASE WHEN $m.id > ? THEN $m.qty ELSE 0 END) AS after_qty",
                array_fill(0, 7, $endId));

        $num = fn (string $col) => 'COALESCE('.px('m').".$col, 0)";
        $closingSql = 'COALESCE('.px('s').'.qty, 0) - '.$num('after_qty');
        $netSql = $num('in_qty').' - '.$num('out_qty');

        $base = DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'products.id')->where('s.branch_id', '=', $branchId))
            ->leftJoinSub($agg, 'm', 'm.product_id', '=', 'products.id')
            // Inactive items still show when they moved in the period.
            ->where(fn ($w) => $w->where('products.is_active', true)->orWhereRaw($num('moves').' > 0'));
        if ($request->filled('category')) {
            $base->where('products.category_id', (int) $request->input('category'));
        }
        if ($request->filled('brand')) {
            $base->where('products.brand_id', (int) $request->input('brand'));
        }
        ProductSearch::apply($base, (string) $request->input('q', ''));

        // Header cards, before the show filter is applied.
        $totals = (clone $base)->selectRaw('COUNT(*) AS items, SUM('.$num('moves').' > 0) AS moved, SUM('.$num('moves').' = 0) AS idle,
            COALESCE(SUM('.$num('in_qty').'), 0) AS in_qty, COALESCE(SUM('.$num('out_qty').'), 0) AS out_qty,
            COALESCE(SUM('.$num('out_qty').' * '.px('products').'.cost_price), 0) AS out_cost')->first();

        $q = (clone $base)->select('products.id', 'products.code', 'products.name', 'products.unit', 'c.name as category',
            DB::raw($num('moves').' AS moves'), DB::raw($num('in_qty').' AS in_qty'), DB::raw($num('out_qty').' AS out_qty'),
            DB::raw($num('purchase_in').' AS purchase_in'), DB::raw($num('return_in').' AS return_in'),
            DB::raw($num('sale_out').' AS sale_out'),
            DB::raw("($closingSql) - ($netSql) AS opening"), DB::raw("$closingSql AS closing"));

        match ($show) {
            'moved' => $q->whereRaw($num('moves').' > 0'),
            'in' => $q->whereRaw($num('in_qty').' > 0'),
            'out' => $q->whereRaw($num('out_qty').' > 0'),
            'none' => $q->whereRaw($num('moves').' = 0'),
            default => null,
        };
        match ($sort) {
            'in' => $q->orderByDesc('in_qty')->orderBy('products.name'),
            'closing' => $q->orderBy('closing')->orderBy('products.name'),
            'name' => $q->orderBy('products.name'),
            default => $q->orderByDesc('out_qty')->orderBy('products.name'),
        };
        $q->orderBy('products.id');

        if ($request->input('export') === 'csv') {
            return $this->stockMovementCsv($q, $branchId, $endId, $range);
        }

        $rows = $q->paginate(50)->withQueryString();
        $this->addLastMovement($rows->getCollection(), $branchId, $endId, $range[1]);

        return view('reports.stock-movement', [
            'rows' => $rows, 'range' => $range, 'days' => $days, 'show' => $show, 'sort' => $sort, 'totals' => $totals,
            'categories' => \App\Models\Category::activeCached(),
            'brands' => \App\Models\Brand::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Fast / slow moving and dead stock (current branch).
     *
     * Per item: current stock, net qty sold in the period (sales - sales returns), bills,
     * sales value, average per month, stock cover (how many days the current stock lasts
     * at that rate), stock value at cost, last sold and last received (stock age).
     *
     * Class, from net qty sold in the period, among items that sold at all:
     *   fast = top 20 %, slow = bottom 30 %, normal = the rest, none = no sale.
     *
     *  - show=all | fast | normal | slow | none (no sale) | dead (no sale AND stock > 0)
     *  - sort=sold | stock | value | cover | last | name, dir=asc|desc
     *  - stock_min / stock_max narrow the current stock (e.g. 1 to 10)
     */
    public function itemMovement(Request $request)
    {
        $branchId = app('currentBranch')->id;
        $range = $this->range($request);
        if (! $request->filled('from') && ! $request->filled('to')) {
            $range = [now()->subDays(89)->toDateString(), now()->toDateString()];
        }
        $days = (int) Carbon::parse($range[0])->diffInDays(Carbon::parse($range[1])) + 1;
        $show = in_array($request->input('show'), ['fast', 'normal', 'slow', 'none', 'dead'], true) ? $request->input('show') : 'all';
        $sort = in_array($request->input('sort'), ['sold', 'stock', 'value', 'cover', 'last', 'name'], true)
            ? $request->input('sort') : (in_array($show, ['slow', 'none', 'dead'], true) ? 'stock' : 'sold');
        $dir = in_array($request->input('dir'), ['asc', 'desc'], true) ? $request->input('dir') : ($sort === 'name' ? 'asc' : 'desc');

        $sold = DB::table('sale_items as i')
            ->joinSub($this->base($range)->select('id'), 'sa', 'sa.id', '=', 'i.sale_id')
            ->groupBy('i.product_id')
            ->selectRaw(str_replace('{i}', px('i'), '{i}.product_id, SUM({i}.qty * {i}.unit_factor) AS qty, SUM({i}.line_total) AS value, COUNT(DISTINCT {i}.sale_id) AS bills'));
        $returned = DB::table('sale_return_items as ri')
            ->join('sale_returns as r', 'r.id', '=', 'ri.sale_return_id')
            ->where('r.branch_id', $branchId)->whereBetween('r.return_date', $range)
            ->groupBy('ri.product_id')
            ->selectRaw(str_replace('{i}', px('ri'), '{i}.product_id, SUM({i}.qty * {i}.unit_factor) AS qty, SUM({i}.line_total) AS value'));

        $stockSql = 'COALESCE('.px('s').'.qty, 0)';
        $netSql = 'COALESCE('.px('sd').'.qty, 0) - COALESCE('.px('rt').'.qty, 0)';
        $valueSql = 'COALESCE('.px('sd').'.value, 0) - COALESCE('.px('rt').'.value, 0)';
        $stockValSql = "CASE WHEN $stockSql > 0 THEN $stockSql * ".px('products').'.cost_price ELSE 0 END';
        $coverSql = "CASE WHEN ($netSql) > 0 THEN GREATEST($stockSql, 0) * $days / ($netSql) END";

        // Class thresholds over every selling item of the branch (filters don't move them).
        $nets = DB::query()->fromSub(
            DB::table('products')->joinSub($sold, 'sd', 'sd.product_id', '=', 'products.id')
                ->leftJoinSub($returned, 'rt', 'rt.product_id', '=', 'products.id')
                ->selectRaw("$netSql AS net"), 'x')
            ->where('net', '>', 0)->orderBy('net')->pluck('net')->map(fn ($n) => (float) $n)->all();
        $pick = fn (float $p) => $nets[(int) min(count($nets) - 1, max(0, floor(count($nets) * $p)))];
        $fastMin = $nets ? $pick(0.8) : 1e15; // top 20 % (nothing sold: nobody is fast)
        $slowMax = $nets ? $pick(0.3) : 0;    // bottom 30 %
        if ($slowMax >= $fastMin) { // few sellers / all equal: no "normal" band
            $slowMax = $fastMin - 0.0001;
        }

        $base = DB::table('products')
            ->join('categories as c', 'c.id', '=', 'products.category_id')
            ->leftJoin('product_stocks as s', fn ($j) => $j->on('s.product_id', '=', 'products.id')->where('s.branch_id', '=', $branchId))
            ->leftJoinSub($sold, 'sd', 'sd.product_id', '=', 'products.id')
            ->leftJoinSub($returned, 'rt', 'rt.product_id', '=', 'products.id')
            ->where(fn ($w) => $w->where('products.is_active', true)->orWhereRaw("($netSql) <> 0"));
        if ($request->filled('category')) {
            $base->where('products.category_id', (int) $request->input('category'));
        }
        if ($request->filled('brand')) {
            $base->where('products.brand_id', (int) $request->input('brand'));
        }
        if ($request->filled('stock_min')) {
            $base->whereRaw("$stockSql >= ?", [(float) $request->input('stock_min')]);
        }
        if ($request->filled('stock_max')) {
            $base->whereRaw("$stockSql <= ?", [(float) $request->input('stock_max')]);
        }
        ProductSearch::apply($base, (string) $request->input('q', ''));

        // Header cards, before the show filter is applied.
        $totals = (clone $base)->selectRaw("COUNT(*) AS items,
            SUM(($netSql) >= ?) AS fast, SUM(($netSql) > ? AND ($netSql) < ?) AS normal,
            SUM(($netSql) > 0 AND ($netSql) <= ?) AS slow, SUM(($netSql) <= 0) AS none,
            SUM(($netSql) <= 0 AND $stockSql > 0) AS dead,
            COALESCE(SUM(CASE WHEN ($netSql) <= 0 THEN $stockValSql ELSE 0 END), 0) AS dead_value,
            COALESCE(SUM($stockValSql), 0) AS stock_value", [$fastMin, $slowMax, $fastMin, $slowMax])->first();

        $q = (clone $base)->select('products.id', 'products.code', 'products.name', 'products.unit', 'products.cost_price',
            'c.name as category', DB::raw("$stockSql AS stock"), DB::raw("$netSql AS sold"), DB::raw("$valueSql AS sales_value"),
            DB::raw('COALESCE('.px('sd').'.bills, 0) AS bills'), DB::raw('COALESCE('.px('rt').'.qty, 0) AS returned'),
            DB::raw("$stockValSql AS stock_value"), DB::raw("$coverSql AS cover"));

        match ($show) {
            'fast' => $q->whereRaw("($netSql) >= ?", [$fastMin]),
            'normal' => $q->whereRaw("($netSql) > ? AND ($netSql) < ?", [$slowMax, $fastMin]),
            'slow' => $q->whereRaw("($netSql) > 0 AND ($netSql) <= ?", [$slowMax]),
            'none' => $q->whereRaw("($netSql) <= 0"),
            'dead' => $q->whereRaw("($netSql) <= 0 AND $stockSql > 0"),
            default => null,
        };

        $lastSoldSql = '(SELECT MAX(x.sale_date) FROM '.px('sale_items').' xi JOIN '.px('sales').' x ON x.id = xi.sale_id
            WHERE xi.product_id = '.px('products').".id AND x.branch_id = $branchId AND x.status = 'completed')";
        match ($sort) {
            'stock' => $q->orderBy('stock', $dir)->orderBy('sold'),
            'value' => $q->orderBy('stock_value', $dir),
            // No-sale items have no cover: they are the most over-stocked, so they go with "desc" first.
            'cover' => $q->orderByRaw("COALESCE($coverSql, 99999999) $dir"),
            'last' => $q->orderByRaw("COALESCE($lastSoldSql, '1900-01-01') $dir"),
            'name' => $q->orderBy('products.name', $dir),
            default => $q->orderBy('sold', $dir)->orderByDesc('stock'),
        };
        $q->orderBy('products.name')->orderBy('products.id');

        $classify = fn ($r) => $r->sold <= 0 ? 'none' : ($r->sold >= $fastMin ? 'fast' : ($r->sold <= $slowMax ? 'slow' : 'normal'));

        if ($request->input('export') === 'csv') {
            return $this->itemMovementCsv($q, $branchId, $range, $days, $classify);
        }

        $rows = $q->paginate(50)->withQueryString();
        $this->addSoldReceived($rows->getCollection(), $branchId);
        $rows->getCollection()->each(fn ($r) => $r->class = $classify($r));

        return view('reports.item-movement', [
            'rows' => $rows, 'range' => $range, 'days' => $days, 'show' => $show, 'sort' => $sort, 'dir' => $dir,
            'totals' => $totals, 'fastMin' => $fastMin, 'slowMax' => $slowMax,
            'categories' => \App\Models\Category::activeCached(),
            'brands' => \App\Models\Brand::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Last sold date (any time) and last received date / stock age, read only for the given rows. */
    private function addSoldReceived($rows, int $branchId): void
    {
        $ids = $rows->pluck('id')->all();
        $lastSold = $lastIn = collect();
        if ($ids) {
            $lastSold = DB::table('sale_items as i')
                ->join('sales as sa', 'sa.id', '=', 'i.sale_id')
                ->where('sa.branch_id', $branchId)->where('sa.status', 'completed')
                ->whereIn('i.product_id', $ids)->groupBy('i.product_id')
                ->selectRaw('i.product_id, MAX('.px('sa').'.sale_date) AS d')->pluck('d', 'product_id');
            $lastIn = DB::table('stock_movements')->where('branch_id', $branchId)->whereIn('product_id', $ids)
                ->whereIn('type', ['purchase', 'stock_in', 'opening'])->groupBy('product_id')
                ->selectRaw('product_id, MAX(created_at) AS d')->pluck('d', 'product_id');
        }
        $today = now()->startOfDay();

        $rows->each(function ($r) use ($lastSold, $lastIn, $today) {
            $r->last_sold = isset($lastSold[$r->id]) ? Carbon::parse($lastSold[$r->id]) : null;
            $r->last_in = isset($lastIn[$r->id]) ? Carbon::parse($lastIn[$r->id]) : null;
            $r->sold_ago = $r->last_sold ? (int) $r->last_sold->copy()->startOfDay()->diffInDays($today) : null;
            $r->in_ago = $r->last_in ? (int) $r->last_in->copy()->startOfDay()->diffInDays($today) : null;
        });
    }

    private function itemMovementCsv($q, int $branchId, array $range, int $days, \Closure $classify)
    {
        $file = 'fast-slow-moving-'.app('currentBranch')->code.'-'.$range[0].'-to-'.$range[1].'.csv';
        $names = ['fast' => 'Fast', 'normal' => 'Normal', 'slow' => 'Slow', 'none' => 'No sale'];

        return response()->streamDownload(function () use ($q, $branchId, $days, $classify, $names) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Sinhala names correctly
            fputcsv($out, ['Code', 'Item', 'Category', 'Unit', 'Class', 'Stock now', 'Sold (net)', 'Returned', 'Bills', 'Sales value',
                'Avg per month', 'Stock cover (days)', 'Cost price', 'Stock value (cost)', 'Last sold', 'Days since sold',
                'Last received', 'Days since received']);
            $page = 1;
            do {
                $chunk = (clone $q)->forPage($page++, 500)->get();
                $this->addSoldReceived($chunk, $branchId);
                foreach ($chunk as $r) {
                    fputcsv($out, [$r->code, $r->name, $r->category, $r->unit, $names[$classify($r)], (float) $r->stock, (float) $r->sold,
                        (float) $r->returned, (int) $r->bills, round((float) $r->sales_value, 2), round($r->sold / $days * 30, 2),
                        $r->cover === null ? '' : (int) round($r->cover), (float) $r->cost_price, round((float) $r->stock_value, 2),
                        $r->last_sold?->toDateString(), $r->sold_ago, $r->last_in?->toDateString(), $r->in_ago]);
                }
            } while ($chunk->count() === 500);
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Last movement (up to the end of the period) and idle days, read only for the given rows. */
    private function addLastMovement($rows, int $branchId, int $endId, string $to): void
    {
        $ids = $rows->pluck('id')->all();
        $last = collect();
        if ($ids && $endId) {
            // (product_id, branch_id, id) index: one short lookup per product.
            $lastIds = DB::table('stock_movements')->where('branch_id', $branchId)->whereIn('product_id', $ids)
                ->where('id', '<=', $endId)->groupBy('product_id')->selectRaw('MAX(id) AS id');
            $last = DB::table('stock_movements as sm')->joinSub($lastIds, 'x', 'x.id', '=', 'sm.id')
                ->get(['sm.product_id', 'sm.type', 'sm.created_at'])->keyBy('product_id');
        }
        $end = Carbon::parse($to)->startOfDay();

        $rows->each(function ($r) use ($last, $end) {
            $l = $last[$r->id] ?? null;
            $r->last_type = $l->type ?? null;
            $r->last_at = $l ? Carbon::parse($l->created_at) : null;
            $r->idle_days = $l ? (int) $r->last_at->copy()->startOfDay()->diffInDays($end) : null;
        });
    }

    private function stockMovementCsv($q, int $branchId, int $endId, array $range)
    {
        $file = 'stock-movement-'.app('currentBranch')->code.'-'.$range[0].'-to-'.$range[1].'.csv';

        return response()->streamDownload(function () use ($q, $branchId, $endId, $range) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Sinhala names correctly
            fputcsv($out, ['Code', 'Item', 'Category', 'Unit', 'Opening', 'In (total)', 'Purchased / stock in', 'Returned (void / sales return)',
                'Out (total)', 'Sold', 'Closing', 'Status', 'Last movement', 'Last movement type', 'Idle days']);
            $page = 1;
            do {
                $chunk = (clone $q)->forPage($page++, 500)->get();
                $this->addLastMovement($chunk, $branchId, $endId, $range[1]);
                foreach ($chunk as $r) {
                    fputcsv($out, [$r->code, $r->name, $r->category, $r->unit, (float) $r->opening, (float) $r->in_qty,
                        (float) $r->purchase_in, (float) $r->return_in, (float) $r->out_qty, (float) $r->sale_out, (float) $r->closing,
                        $r->closing > 0 ? 'In stock' : 'Out of stock', $r->last_at?->format('Y-m-d H:i'), $r->last_type, $r->idle_days]);
                }
            } while ($chunk->count() === 500);
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Adds last sold date, last supplier / cost and a suggested order qty to each row. */
    private function enrichStockRows($rows, int $branchId): void
    {
        $ids = $rows->pluck('id')->all();
        if (! $ids) {
            return;
        }

        $lastSold = DB::table('sale_items as i')
            ->join('sales as sa', 'sa.id', '=', 'i.sale_id')
            ->where('sa.branch_id', $branchId)->where('sa.status', 'completed')
            ->whereIn('i.product_id', $ids)
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, MAX('.px('sa').'.sale_date) AS d')
            ->pluck('d', 'product_id');

        $lastItem = DB::table('purchase_items as pi')
            ->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->where('p.branch_id', $branchId)
            ->whereIn('pi.product_id', $ids)
            ->groupBy('pi.product_id')
            ->selectRaw('MAX('.px('pi').'.id) AS id');
        $lastBuy = DB::table('purchase_items as pi')
            ->joinSub($lastItem, 'x', 'x.id', '=', 'pi.id')
            ->join('purchases as p', 'p.id', '=', 'pi.purchase_id')
            ->join('suppliers as su', 'su.id', '=', 'p.supplier_id')
            ->get(['pi.product_id', DB::raw('ROUND('.px('pi').'.unit_cost / '.px('pi').'.unit_factor, 2) AS unit_cost'), 'p.purchase_date', 'su.name as supplier', 'su.phone as supplier_phone'])
            ->keyBy('product_id');

        $rows->each(function ($r) use ($lastSold, $lastBuy) {
            $b = $lastBuy[$r->id] ?? null;
            $r->last_sold = $lastSold[$r->id] ?? null;
            $r->supplier = $b->supplier ?? null;
            $r->supplier_phone = $b->supplier_phone ?? null;
            $r->last_cost = $b ? (float) $b->unit_cost : (float) $r->cost_price;
            $r->last_purchase = $b->purchase_date ?? null;
            // Enough to cover ~30 days of sales, and at least twice the re-order level.
            $target = max((float) $r->sold_30, 2 * (float) $r->reorder_level);
            $r->suggested = max(ceil($target - (float) $r->stock), 0);
        });
    }

    private function outOfStockCsv($q, int $branchId, string $show)
    {
        $file = ($show === 'out' ? 'out-of-stock' : 'reorder-list').'-'.app('currentBranch')->code.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($q, $branchId) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Sinhala names correctly
            fputcsv($out, ['Code', 'Barcode', 'Product', 'Category', 'Unit', 'Stock', 'Re-order level', 'Sold (30 days)',
                'Last sold', 'Last supplier', 'Supplier phone', 'Last cost', 'Suggested order qty', 'Order value']);
            $page = 1;
            do {
                $chunk = (clone $q)->forPage($page++, 500)->get();
                $this->enrichStockRows($chunk, $branchId);
                foreach ($chunk as $r) {
                    fputcsv($out, [$r->code, $r->barcode, $r->name, $r->category, $r->unit, (float) $r->stock,
                        (float) $r->reorder_level, (float) $r->sold_30, $r->last_sold, $r->supplier, $r->supplier_phone,
                        $r->last_cost, $r->suggested, round($r->suggested * $r->last_cost, 2)]);
                }
            } while ($chunk->count() === 500);
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
