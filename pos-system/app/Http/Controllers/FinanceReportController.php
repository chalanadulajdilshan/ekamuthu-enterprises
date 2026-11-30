<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Accounting reports: profit & loss, supplier outstanding, purchase prices, payments. */
class FinanceReportController extends Controller
{
    private function range(Request $request): array
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();

        return $from > $to ? [$to, $from] : [$from, $to];
    }

    /**
     * Profit & loss for the current branch, with a daily breakdown.
     *  Net sales     = bills (ex tax) - sales returns (ex tax)
     *  Gross profit  = net sales - cost of goods sold (cost on the bills - cost of returns)
     *  Net profit    = gross profit - damaged stock (at cost) - business expenses
     */
    public function profit(Request $request)
    {
        $range = $this->range($request);
        $b = app('currentBranch')->id;

        $sales = DB::table('sales')->where('branch_id', $b)->where('status', 'completed')->whereBetween('sale_date', $range)
            ->groupBy('sale_date')
            ->selectRaw('sale_date AS d, COUNT(*) AS bills, SUM(subtotal) AS gross, SUM(discount_amount) AS discount,
                SUM(total - tax_amount) AS revenue, SUM(cost_total) AS cost')->get()->keyBy('d');

        $returns = DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')
            ->where('r.branch_id', $b)->whereBetween('r.return_date', $range)->groupBy('r.return_date')
            ->selectRaw(strtr('{r}.return_date AS d, SUM({r}.total - CASE WHEN {s}.total > 0 THEN {r}.total * {s}.tax_amount / {s}.total ELSE 0 END) AS revenue,
                SUM({r}.cost_total) AS cost', ['{r}' => px('r'), '{s}' => px('s')]))->get()->keyBy('d');

        $damages = DB::table('damages')->where('branch_id', $b)->whereBetween('damage_date', $range)
            ->groupBy('damage_date')->selectRaw('damage_date AS d, SUM(total_cost) AS cost')->pluck('cost', 'd');

        $expenseQ = DB::table('cash_entries')->where('branch_id', $b)->where('type', 'expense')->whereBetween('entry_date', $range);
        $expenses = (clone $expenseQ)->groupBy('entry_date')->selectRaw('entry_date AS d, SUM(amount) AS amt')->pluck('amt', 'd');
        $byCategory = (clone $expenseQ)->groupBy('category')->selectRaw('category, SUM(amount) AS amt')->orderByDesc('amt')->get();

        $days = collect($sales->keys())->merge($returns->keys())->merge($damages->keys())->merge($expenses->keys())->unique()->sort()->values();
        $daily = $days->map(function ($d) use ($sales, $returns, $damages, $expenses) {
            $s = $sales[$d] ?? null;
            $r = $returns[$d] ?? null;
            $row = (object) [
                'd' => $d, 'bills' => (int) ($s->bills ?? 0),
                'revenue' => round((float) ($s->revenue ?? 0) - (float) ($r->revenue ?? 0), 2),
                'cost' => round((float) ($s->cost ?? 0) - (float) ($r->cost ?? 0), 2),
                'damages' => round((float) ($damages[$d] ?? 0), 2),
                'expenses' => round((float) ($expenses[$d] ?? 0), 2),
            ];
            $row->gross = round($row->revenue - $row->cost, 2);
            $row->net = round($row->gross - $row->damages - $row->expenses, 2);

            return $row;
        });

        $t = (object) [
            'bills' => $sales->sum('bills'),
            'gross_sales' => (float) $sales->sum('gross'),
            'discount' => (float) $sales->sum('discount'),
            'sales_revenue' => (float) $sales->sum('revenue'),
            'returns' => (float) $returns->sum('revenue'),
            'sales_cost' => (float) $sales->sum('cost'),
            'returns_cost' => (float) $returns->sum('cost'),
            'damages' => (float) $damages->sum(),
            'expenses' => (float) $expenses->sum(),
        ];
        $t->revenue = round($t->sales_revenue - $t->returns, 2);
        $t->cogs = round($t->sales_cost - $t->returns_cost, 2);
        $t->gross = round($t->revenue - $t->cogs, 2);
        $t->net = round($t->gross - $t->damages - $t->expenses, 2);

        return view('finance.profit', compact('range', 'daily', 't', 'byCategory'));
    }

    /**
     * What we owe each supplier, aged by invoice due date (or GRN date when no due date).
     * Unpaid invoice balances = total - settled; anything not tied to an invoice is shown as "other".
     */
    public function supplierOutstanding(Request $request)
    {
        $today = now()->startOfDay();
        $suppliers = Supplier::where('balance', '<>', 0)->orderByDesc('balance')
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->q.'%'))
            ->get(['id', 'name', 'phone', 'balance']);

        $invoices = DB::table('purchases')->whereIn('supplier_id', $suppliers->pluck('id'))->whereColumn('settled', '<', 'total')
            ->get(['supplier_id', 'purchase_date', 'due_date', DB::raw('total - settled AS due')])->groupBy('supplier_id');

        $buckets = ['current' => 'Not yet due', 'd30' => '1–30 days', 'd60' => '31–60 days', 'd90' => '61–90 days', 'd90p' => 'Over 90 days'];
        $totals = array_fill_keys(array_keys($buckets), 0.0) + ['other' => 0.0, 'balance' => 0.0];

        foreach ($suppliers as $s) {
            $row = array_fill_keys(array_keys($buckets), 0.0);
            $oldest = null;
            foreach ($invoices[$s->id] ?? [] as $inv) {
                $due = Carbon::parse($inv->due_date ?: $inv->purchase_date);
                $late = $due->lt($today) ? (int) $due->diffInDays($today) : 0;
                $key = $late <= 0 ? 'current' : ($late <= 30 ? 'd30' : ($late <= 60 ? 'd60' : ($late <= 90 ? 'd90' : 'd90p')));
                $row[$key] += (float) $inv->due;
                $oldest = $oldest === null || $inv->purchase_date < $oldest ? $inv->purchase_date : $oldest;
            }
            $s->aging = $row;
            $s->other = round((float) $s->balance - array_sum($row), 2);
            $s->oldest = $oldest;
            foreach ($row as $k => $v) {
                $totals[$k] += $v;
            }
            $totals['other'] += $s->other;
            $totals['balance'] += (float) $s->balance;
        }

        return view('finance.supplier-outstanding', compact('suppliers', 'buckets', 'totals'));
    }

    /** Purchase price history of one item (or the latest GRN lines of all items). Costs shown per unit bought and per base unit. */
    public function priceHistory(Request $request)
    {
        $product = $request->filled('product') ? DB::table('products')->where('id', (int) $request->product)->first(['id', 'code', 'name', 'unit', 'sell_price', 'cost_price']) : null;

        $q = DB::table('purchase_items as i')
            ->join('purchases as p', 'p.id', '=', 'i.purchase_id')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->join('products as pr', 'pr.id', '=', 'i.product_id')
            ->select('i.qty', 'i.unit', 'i.unit_factor', 'i.unit_cost', 'p.id as purchase_id', 'p.ref_no', 'p.invoice_no', 'p.purchase_date',
                's.id as supplier_id', 's.name as supplier', 'pr.id as product_id', 'pr.code', 'pr.name', 'pr.unit as base_unit',
                DB::raw('ROUND('.px('i').'.unit_cost / '.px('i').'.unit_factor, 2) AS base_cost'));
        if ($product) {
            $q->where('i.product_id', $product->id);
        }
        if ($request->filled('supplier')) {
            $q->where('p.supplier_id', (int) $request->supplier);
        }

        $stats = $product ? tap(clone $q, fn ($c) => $c->columns = null)->selectRaw('MIN(ROUND('.px('i').'.unit_cost / '.px('i').'.unit_factor, 2)) AS min_cost,
            MAX(ROUND('.px('i').'.unit_cost / '.px('i').'.unit_factor, 2)) AS max_cost,
            SUM('.px('i').'.line_total) / NULLIF(SUM('.px('i').'.qty * '.px('i').'.unit_factor), 0) AS avg_cost, COUNT(*) AS n')->first() : null;

        $rows = $q->orderByDesc('p.purchase_date')->orderByDesc('i.id')->paginate(40)->withQueryString();
        // Change vs the previous (older) purchase of the same item on this page.
        $items = $rows->getCollection();
        foreach ($items as $k => $r) {
            $prev = $items->slice($k + 1)->firstWhere('product_id', $r->product_id);
            $r->change = $prev && (float) $prev->base_cost > 0 ? round(((float) $r->base_cost - (float) $prev->base_cost) / (float) $prev->base_cost * 100, 1) : null;
        }

        return view('finance.price-history', [
            'product' => $product, 'stats' => $stats, 'rows' => $rows,
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Payments made to suppliers: later payments + amounts paid on GRNs. */
    public function supplierPayments(Request $request)
    {
        $range = $this->range($request);
        $b = app('currentBranch')->id;
        $method = $request->input('method');

        $pay = DB::table('supplier_payments as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->leftJoin('purchases as p', 'p.id', '=', 'sp.purchase_id')->leftJoin('users as u', 'u.id', '=', 'sp.user_id')
            ->where('sp.branch_id', $b)->whereBetween(DB::raw('DATE('.px('sp').'.created_at)'), $range)
            ->when($method, fn ($q) => $q->where('sp.method', $method))
            ->selectRaw(strtr("DATE({sp}.created_at) AS d, {sp}.created_at AS t, 'Payment' AS kind, {sp}.supplier_id, {s}.name AS supplier,
                {sp}.method, {sp}.ref_no, COALESCE({p}.invoice_no, {p}.ref_no) AS invoice, {sp}.note, {sp}.amount, {u}.name AS user_name",
                ['{sp}' => px('sp'), '{s}' => px('s'), '{p}' => px('p'), '{u}' => px('u')]));

        $grn = DB::table('purchases as p')->join('suppliers as s', 's.id', '=', 'p.supplier_id')->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.branch_id', $b)->where('p.paid', '>', 0)->whereBetween('p.purchase_date', $range)
            ->when($method, fn ($q) => $q->where('p.payment_method', $method))
            ->selectRaw(strtr("{p}.purchase_date AS d, {p}.created_at AS t, 'Paid on GRN' AS kind, {p}.supplier_id, {s}.name AS supplier,
                {p}.payment_method AS method, NULL AS ref_no, COALESCE({p}.invoice_no, {p}.ref_no) AS invoice, {p}.note, {p}.paid AS amount, {u}.name AS user_name",
                ['{p}' => px('p'), '{s}' => px('s'), '{u}' => px('u')]));

        $rows = DB::query()->fromSub($pay->unionAll($grn), 'x')->orderByDesc('d')->orderByDesc('t')->get();

        return view('finance.payments', [
            'title' => 'Supplier Payments', 'range' => $range, 'rows' => $rows, 'party' => 'Supplier', 'partyRoute' => 'suppliers.show', 'partyKey' => 'supplier_id',
            'byMethod' => $rows->groupBy('method')->map->sum('amount'), 'total' => $rows->sum('amount'),
            'methods' => ['cash' => 'Cash', 'bank' => 'Bank', 'cheque' => 'Cheque', 'card' => 'Card'],
        ]);
    }

    /** Money collected from credit customers (payments on account). */
    public function customerCollections(Request $request)
    {
        $range = $this->range($request);
        $method = $request->input('method');

        $rows = DB::table('customer_payments as cp')->join('customers as c', 'c.id', '=', 'cp.customer_id')->leftJoin('users as u', 'u.id', '=', 'cp.user_id')
            ->where('cp.branch_id', app('currentBranch')->id)->whereBetween(DB::raw('DATE('.px('cp').'.created_at)'), $range)
            ->when($method, fn ($q) => $q->where('cp.method', $method))
            ->orderByDesc('cp.id')
            ->selectRaw(strtr("DATE({cp}.created_at) AS d, {cp}.created_at AS t, 'Collection' AS kind, {cp}.customer_id, {c}.name AS customer,
                {cp}.method, {cp}.ref_no, NULL AS invoice, {cp}.note, {cp}.amount, {u}.name AS user_name, {c}.balance",
                ['{cp}' => px('cp'), '{c}' => px('c'), '{u}' => px('u')]))->get();

        return view('finance.payments', [
            'title' => 'Customer Collections', 'range' => $range, 'rows' => $rows, 'party' => 'Customer', 'partyRoute' => 'customers.show', 'partyKey' => 'customer_id',
            'byMethod' => $rows->groupBy('method')->map->sum('amount'), 'total' => $rows->sum('amount'),
            'methods' => ['cash' => 'Cash', 'bank' => 'Bank', 'cheque' => 'Cheque', 'card' => 'Card'],
            'outstanding' => (float) DB::table('customers')->where('balance', '>', 0)->sum('balance'),
        ]);
    }
}
