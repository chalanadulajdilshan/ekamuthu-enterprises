<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\DocNumber;
use App\Services\Units;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Purchase orders: what was ordered from a supplier. Goods are received against a PO with
 * one or more GRNs (partial receiving); each GRN raises the lines' received qty and the
 * PO moves open -> partial -> received. A PO can be closed short or cancelled.
 */
class PurchaseOrderController extends Controller
{
    public function index(Request $request)
    {
        $q = DB::table('purchase_orders as o')
            ->join('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->where('o.branch_id', app('currentBranch')->id)
            ->select('o.id', 'o.po_no', 'o.po_date', 'o.expected_date', 'o.status', 'o.total', 's.name as supplier');
        if ($request->filled('status')) {
            $q->where('o.status', $request->status);
        } elseif (! $request->has('status')) {
            $q->whereIn('o.status', ['open', 'partial']);
        }
        if ($request->filled('supplier')) {
            $q->where('o.supplier_id', (int) $request->supplier);
        }
        if ($term = trim((string) $request->q)) {
            $q->where('o.po_no', 'like', '%'.addcslashes($term, '%_').'%');
        }

        return view('purchase-orders.index', [
            'orders' => $q->orderByDesc('o.id')->paginate(25)->withQueryString(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create()
    {
        return view('purchase-orders.create', [
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'po_date' => 'required|date',
            'expected_date' => 'nullable|date|after_or_equal:po_date',
            'note' => 'nullable|string|max:255',
            'items' => 'required|array|min:1|max:300',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.qty' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
        ]);
        $branch = app('currentBranch');

        $po = DB::transaction(function () use ($data, $branch, $request) {
            $products = DB::table('products')->whereIn('id', array_column($data['items'], 'product_id'))->get(['id', 'name', 'unit'])->keyBy('id');
            $units = Units::load(array_map(fn ($it) => (int) ($it['unit_id'] ?? 0), $data['items']));
            $lines = [];
            foreach ($data['items'] as $it) {
                $p = $products[(int) $it['product_id']];
                $u = Units::resolve($p, (int) ($it['unit_id'] ?? 0), $units);
                $qty = round((float) $it['qty'], 3);
                $cost = round((float) $it['unit_cost'], 2);
                $lines[] = ['product_id' => $p->id, 'unit' => $u['unit'], 'unit_factor' => $u['factor'],
                    'qty' => $qty, 'unit_cost' => $cost, 'line_total' => round($qty * $cost, 2)];
            }

            $po = PurchaseOrder::create([
                'po_no' => DocNumber::next('po:'.$branch->id, 'PO-'.$branch->code),
                'supplier_id' => $data['supplier_id'],
                'branch_id' => $branch->id,
                'user_id' => $request->user()->id,
                'po_date' => $data['po_date'],
                'expected_date' => $data['expected_date'] ?? null,
                'status' => 'open',
                'total' => round(array_sum(array_column($lines, 'line_total')), 2),
                'note' => $data['note'] ?? null,
            ]);
            DB::table('purchase_order_items')->insert(array_map(fn ($l) => $l + ['purchase_order_id' => $po->id], $lines));

            return $po;
        });

        return redirect()->route('purchase-orders.show', $po)->with('ok', "Purchase order {$po->po_no} saved.");
    }

    public function show(PurchaseOrder $purchaseOrder)
    {
        abort_unless($purchaseOrder->branch_id === app('currentBranch')->id, 404);
        $purchaseOrder->load(['supplier:id,name,phone,address', 'user:id,name', 'items.product:id,code,name,unit',
            'purchases' => fn ($q) => $q->select('id', 'purchase_order_id', 'ref_no', 'purchase_date', 'invoice_no', 'total')]);

        return view('purchase-orders.show', ['po' => $purchaseOrder, 'print' => request()->boolean('print')]);
    }

    /** cancel: nothing received yet -> cancelled. close: part received, the rest won't come -> received. */
    public function status(Request $request, PurchaseOrder $purchaseOrder)
    {
        abort_unless($purchaseOrder->branch_id === app('currentBranch')->id, 404);
        $action = $request->validate(['action' => 'required|in:cancel,close'])['action'];
        abort_if(in_array($purchaseOrder->status, ['received', 'cancelled'], true), 422, 'This purchase order is already closed.');

        if ($action === 'cancel') {
            abort_if($purchaseOrder->status !== 'open', 422, 'Goods were already received on this order – close it instead.');
            $purchaseOrder->update(['status' => 'cancelled']);

            return back()->with('ok', "{$purchaseOrder->po_no} cancelled.");
        }
        $purchaseOrder->update(['status' => 'received']);

        return back()->with('ok', "{$purchaseOrder->po_no} closed – remaining qty will not be received.");
    }
}
