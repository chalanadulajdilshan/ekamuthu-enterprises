<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Services\PurchaseReturnService;
use App\Services\Units;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Goods returned to a supplier (damaged on arrival, wrong item, over-supplied ...). */
class PurchaseReturnController extends Controller
{
    public function index(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();
        $range = $from > $to ? [$to, $from] : [$from, $to];

        $q = DB::table('purchase_returns as r')
            ->join('suppliers as s', 's.id', '=', 'r.supplier_id')
            ->leftJoin('purchases as p', 'p.id', '=', 'r.purchase_id')
            ->where('r.branch_id', app('currentBranch')->id)->whereBetween('r.return_date', $range)
            ->select('r.id', 'r.return_no', 'r.return_date', 'r.total', 'r.refund_method', 'r.reason', 's.name as supplier', 'p.ref_no as grn');
        if ($request->filled('supplier')) {
            $q->where('r.supplier_id', (int) $request->supplier);
        }

        return view('purchase-returns.index', [
            'range' => $range,
            'total' => (float) (clone $q)->sum('r.total'),
            'rows' => $q->orderByDesc('r.id')->paginate(25)->withQueryString(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** ?purchase=ID fills in that GRN's lines (qty 0 – enter what goes back); ?supplier=ID preselects. */
    public function create(Request $request)
    {
        $purchase = null;
        $initial = [];
        if ($request->filled('purchase')) {
            $purchase = Purchase::with('supplier:id,name')->findOrFail((int) $request->purchase);
            $items = DB::table('purchase_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
                ->where('i.purchase_id', $purchase->id)
                ->get(['i.unit', 'i.unit_factor', 'i.qty', 'i.unit_cost', 'p.id as pid', 'p.code', 'p.name', 'p.unit as base_unit', 'p.cost_price', 'p.sell_price']);
            $units = Units::forProducts($items->mapWithKeys(fn ($r) => [$r->pid => (float) $r->sell_price])->all());
            foreach ($items as $r) {
                $initial[] = [
                    'product' => ['id' => $r->pid, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->base_unit, 'units' => $units[$r->pid] ?? [],
                        'cost_price' => (float) $r->cost_price, 'sell_price' => (float) $r->sell_price,
                        'last_cost' => (float) $r->unit_factor > 0 ? round((float) $r->unit_cost / (float) $r->unit_factor, 4) : null],
                    'unit_id' => collect($units[$r->pid] ?? [])->firstWhere('name', $r->unit)['id'] ?? null,
                    'qty' => (float) $r->qty, 'unit_cost' => (float) $r->unit_cost,
                ];
            }
        }

        return view('purchase-returns.create', [
            'purchase' => $purchase,
            'initial' => $initial,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_id' => 'nullable|integer',
            'return_date' => 'required|date|before_or_equal:today',
            'refund_method' => 'required|in:credit,cash',
            'reason' => 'nullable|string|max:200',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.qty' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
        ]);
        $ret = PurchaseReturnService::create($data, $request->user(), app('currentBranch'));

        return redirect()->route('purchase-returns.show', $ret)->with('ok', "Purchase return {$ret->return_no} saved – stock reduced.");
    }

    public function show(PurchaseReturn $purchaseReturn)
    {
        $purchaseReturn->load(['supplier:id,name,phone', 'purchase:id,ref_no,invoice_no', 'user:id,name', 'items.product:id,code,name,unit']);

        return view('purchase-returns.show', ['ret' => $purchaseReturn]);
    }
}
