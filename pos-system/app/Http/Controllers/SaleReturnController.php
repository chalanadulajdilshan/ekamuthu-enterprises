<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\SaleReturnService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Sales returns for the current branch (all users, from the POS). */
class SaleReturnController extends Controller
{
    public function index(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();
        $range = $from > $to ? [$to, $from] : [$from, $to];

        $q = DB::table('sale_returns as r')
            ->join('sales as s', 's.id', '=', 'r.sale_id')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.branch_id', app('currentBranch')->id)
            ->whereBetween('r.return_date', $range);
        if ($term = trim((string) $request->q)) {
            $like = '%'.addcslashes($term, '%_').'%';
            $q->where(fn ($w) => $w->where('r.return_no', 'like', $like)->orWhere('s.bill_no', 'like', $like));
        }

        $totals = (clone $q)->selectRaw('COUNT(*) AS n, COALESCE(SUM('.px('r').'.total), 0) AS total,
            COALESCE(SUM(CASE WHEN '.px('r').".refund_method = 'cash' THEN ".px('r').'.total ELSE 0 END), 0) AS cash')->first();

        $rows = $q->select('r.id', 'r.return_no', 'r.created_at', 'r.item_count', 'r.total', 'r.refund_method', 'r.reason',
            's.id as sale_id', 's.bill_no', 'c.name as customer', 'u.name as cashier')
            ->orderByDesc('r.id')->paginate(30)->withQueryString();

        return view('returns.index', compact('range', 'rows', 'totals'));
    }

    /** Find a bill by its number, then show its lines with the qty still returnable. */
    public function create(Request $request)
    {
        $branch = app('currentBranch');
        $term = strtoupper(trim((string) $request->input('bill')));
        $sale = null;
        $lines = collect();

        if ($term !== '') {
            // "125" -> "HS-000125" for the current branch; a full number is used as typed.
            $billNo = ctype_digit($term) ? $branch->code.'-'.str_pad($term, 6, '0', STR_PAD_LEFT) : $term;
            $sale = Sale::where('branch_id', $branch->id)->where('bill_no', $billNo)
                ->with(['customer:id,name,phone', 'user:id,name'])->first();

            if (! $sale) {
                return redirect()->route('returns.create')->withInput()
                    ->withErrors(['bill' => "Bill {$billNo} was not found in {$branch->name}."]);
            }

            $done = SaleReturnService::returnedQty($sale->id);
            $lines = DB::table('sale_items')->where('sale_id', $sale->id)->orderBy('id')
                ->get(['id', 'product_id', 'name', 'unit', 'qty', 'unit_price', 'line_total'])
                ->each(function ($l) use ($done) {
                    $l->returned = $done[$l->id] ?? 0;
                    $l->left = max(round((float) $l->qty - $l->returned, 3), 0);
                });
            $sale->load(['returns' => fn ($r) => $r->orderBy('id')->with('user:id,name')]);
        }

        return view('returns.create', [
            'sale' => $sale, 'lines' => $lines,
            'factor' => $sale ? SaleReturnService::factor($sale) : 1,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'sale_id' => 'required|integer',
            'qty' => 'required|array',
            'qty.*' => 'nullable|numeric|min:0|max:999999',
            'refund_method' => 'required|in:cash,credit',
            'reason' => 'nullable|string|max:200',
        ]);
        $sale = Sale::where('branch_id', app('currentBranch')->id)->findOrFail($data['sale_id']);

        $ret = SaleReturnService::create($sale, $data['qty'], $data['refund_method'], $data['reason'] ?? null, $request->user());

        return redirect()->route('returns.show', $ret)
            ->with('ok', "Return {$ret->return_no} saved. Refund ".money($ret->total).($ret->refund_method === 'cash' ? ' in cash.' : ' to the customer account.'));
    }

    public function show(Request $request, SaleReturn $saleReturn)
    {
        abort_unless((int) $saleReturn->branch_id === (int) app('currentBranch')->id, 404);
        $saleReturn->load(['items', 'sale:id,bill_no,created_at', 'customer:id,name,phone', 'user:id,name', 'branch:id,name']);

        return view('returns.show', ['ret' => $saleReturn, 'print' => $request->boolean('print')]);
    }
}
