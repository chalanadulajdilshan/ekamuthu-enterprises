<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Purchase;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Services\Units;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PurchaseController extends Controller
{
    public function index(Request $request)
    {
        $q = DB::table('purchases as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('purchase_orders as o', 'o.id', '=', 'p.purchase_order_id')
            ->where('p.branch_id', app('currentBranch')->id)
            ->select('p.id', 'p.ref_no', 'p.invoice_no', 'p.purchase_date', 'p.total', 'p.paid', 'p.settled', 's.name as supplier', 'o.po_no');

        if ($request->filled('from')) {
            $q->where('p.purchase_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $q->where('p.purchase_date', '<=', $request->to);
        }
        if ($request->filled('supplier')) {
            $q->where('p.supplier_id', (int) $request->supplier);
        }
        if ($term = trim((string) $request->q)) {
            $q->where(fn ($w) => $w->where('p.ref_no', 'like', "%{$term}%")->orWhere('p.invoice_no', 'like', "{$term}%"));
        }

        return view('purchases.index', [
            'purchases' => $q->orderByDesc('p.id')->paginate(25)->withQueryString(),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** New GRN. ?po=ID receives against a purchase order: its outstanding lines are filled in. */
    public function create(Request $request)
    {
        $po = null;
        $initial = [];
        if ($request->filled('po')) {
            $po = PurchaseOrder::with('supplier:id,name')->where('branch_id', app('currentBranch')->id)->findOrFail((int) $request->po);
            abort_if(in_array($po->status, ['received', 'cancelled'], true), 422, "{$po->po_no} is already closed.");
            $items = DB::table('purchase_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
                ->where('i.purchase_order_id', $po->id)->whereColumn('i.received_qty', '<', 'i.qty')
                ->get(['i.id', 'i.unit', 'i.unit_factor', 'i.qty', 'i.received_qty', 'i.unit_cost',
                    'p.id as pid', 'p.code', 'p.name', 'p.unit as base_unit', 'p.cost_price', 'p.sell_price']);
            $units = Units::forProducts($items->mapWithKeys(fn ($r) => [$r->pid => (float) $r->sell_price])->all());
            foreach ($items as $r) {
                $unitId = collect($units[$r->pid] ?? [])->firstWhere('name', $r->unit)['id'] ?? null;
                $initial[] = [
                    'product' => ['id' => $r->pid, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->base_unit,
                        'units' => $units[$r->pid] ?? [], 'cost_price' => (float) $r->cost_price, 'sell_price' => (float) $r->sell_price,
                        'last_cost' => (float) $r->unit_factor > 0 ? round((float) $r->unit_cost / (float) $r->unit_factor, 4) : null],
                    'unit_id' => $unitId, 'qty' => round((float) $r->qty - (float) $r->received_qty, 3), 'unit_cost' => (float) $r->unit_cost,
                    'po_item_id' => $r->id, 'ordered' => (float) $r->qty, 'received' => (float) $r->received_qty,
                ];
            }
        }

        return view('purchases.create', [
            'po' => $po,
            'initial' => $initial,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'banks' => BankAccount::where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => 'required|exists:suppliers,id',
            'purchase_order_id' => 'nullable|integer',
            'close_po' => 'nullable|boolean',
            'purchase_date' => 'required|date',
            'invoice_no' => 'nullable|string|max:60',
            'due_date' => 'nullable|date|after_or_equal:purchase_date',
            'discount' => 'nullable|numeric|min:0',
            'paid' => 'nullable|numeric|min:0',
            'payment_method' => 'required|in:cash,bank,cheque,card',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'note' => 'nullable|string|max:255',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.unit_id' => 'nullable|integer',
            'items.*.purchase_order_item_id' => 'nullable|integer',
            'items.*.qty' => 'required|numeric|gt:0',
            'items.*.unit_cost' => 'required|numeric|min:0',
            'items.*.sell_price' => 'nullable|numeric|min:0',
        ]);

        $purchase = PurchaseService::create($data, $request->user(), app('currentBranch'));

        if ($request->boolean('print_labels')) {
            return redirect()->route('purchases.labels', $purchase)->with('ok', "Purchase {$purchase->ref_no} saved and stock updated.");
        }

        return redirect()->route('purchases.show', $purchase)->with('ok', "Purchase {$purchase->ref_no} saved and stock updated.");
    }

    public function show(Purchase $purchase)
    {
        $purchase->load(['supplier:id,name,phone', 'user:id,name', 'order:id,po_no', 'items.product:id,code,name,unit',
            'returns' => fn ($q) => $q->select('id', 'purchase_id', 'return_no', 'return_date', 'total', 'refund_method')]);

        return view('purchases.show', compact('purchase'));
    }

    /**
     * Supplier invoices (GRNs) with what is still owed on each.
     * status: unpaid (default, includes part-paid) | overdue | paid | all
     */
    public function invoices(Request $request)
    {
        $today = now()->toDateString();
        $q = DB::table('purchases as p')
            ->join('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->where('p.branch_id', app('currentBranch')->id)
            ->select('p.id', 'p.ref_no', 'p.invoice_no', 'p.purchase_date', 'p.due_date', 'p.total', 'p.settled',
                's.id as supplier_id', 's.name as supplier', DB::raw(px('p').'.total - '.px('p').'.settled AS due'));
        $status = in_array($request->input('status'), ['overdue', 'paid', 'all'], true) ? $request->input('status') : 'unpaid';
        match ($status) {
            'unpaid' => $q->whereColumn('p.settled', '<', 'p.total'),
            'overdue' => $q->whereColumn('p.settled', '<', 'p.total')->where('p.due_date', '<', $today),
            'paid' => $q->whereColumn('p.settled', '>=', 'p.total'),
            default => null,
        };
        if ($request->filled('supplier')) {
            $q->where('p.supplier_id', (int) $request->supplier);
        }
        if ($term = trim((string) $request->q)) {
            $q->where(fn ($w) => $w->where('p.ref_no', 'like', "%{$term}%")->orWhere('p.invoice_no', 'like', "%{$term}%"));
        }

        $sumQ = clone $q;
        $sumQ->columns = null; // drop the list columns, keep the filters
        $sum = $sumQ->selectRaw(strtr('COUNT(*) AS n, COALESCE(SUM({p}.total), 0) AS total,
            COALESCE(SUM({p}.total - {p}.settled), 0) AS due,
            COALESCE(SUM(CASE WHEN {p}.due_date < ? AND {p}.settled < {p}.total THEN {p}.total - {p}.settled END), 0) AS overdue', ['{p}' => px('p')]), [$today])->first();

        return view('purchases.invoices', [
            'rows' => $q->orderByRaw('COALESCE('.px('p').'.due_date, '.px('p').'.purchase_date)')->orderBy('p.id')->paginate(30)->withQueryString(),
            'sum' => $sum,
            'status' => $status,
            'today' => $today,
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'banks' => BankAccount::where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    /** Barcode labels for the items received on this GRN (one label per base unit by default). */
    public function labels(Purchase $purchase)
    {
        $purchase->load('items.product:id,code,barcode,name,unit,sell_price');

        $labels = $purchase->items->map(fn ($it) => [
            'value' => (string) ($it->product->barcode ?: $it->product->code),
            'name' => $it->product->name,
            'price' => money($it->product->sell_price),
        ])->values();

        return view('purchases.labels', compact('purchase', 'labels'));
    }
}
