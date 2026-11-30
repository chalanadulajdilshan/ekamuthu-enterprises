<?php

namespace App\Http\Controllers;

use App\Models\CashDrawer;
use App\Models\CashEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Cash drawer (till) sessions, one per cashier per branch:
 *  open  – count the float already in the drawer
 *  close – count the cash; expected = float + every cash movement the cashier made since
 *          opening. Over / short is posted to the cash book so it matches the counted cash.
 */
class DrawerController extends Controller
{
    public const NOTES = [5000, 2000, 1000, 500, 100, 50, 20, 10, 5, 2, 1];

    public function index(Request $request)
    {
        $branchId = app('currentBranch')->id;
        $user = $request->user();
        $open = $this->openDrawer($branchId, $user->id);

        $history = CashDrawer::with('user:id,name')->where('branch_id', $branchId)
            ->when(! $user->isAdmin(), fn ($q) => $q->where('user_id', $user->id))
            ->orderByDesc('id')->paginate(15);

        // Admins also see other cashiers' drawers that are still open.
        $othersOpen = $user->isAdmin()
            ? CashDrawer::with('user:id,name')->where('branch_id', $branchId)->where('status', 'open')->where('user_id', '<>', $user->id)->get()
            : collect();

        return view('drawer.index', [
            'open' => $open,
            'summary' => $open ? $this->summary($open) : null,
            'history' => $history,
            'othersOpen' => $othersOpen,
            'notes' => self::NOTES,
        ]);
    }

    public function open(Request $request)
    {
        $data = $request->validate(['opening_float' => 'required|numeric|min:0|max:99999999']);
        $branchId = app('currentBranch')->id;
        if ($this->openDrawer($branchId, $request->user()->id)) {
            return back()->withErrors(['opening_float' => 'Your drawer is already open.']);
        }
        CashDrawer::create([
            'branch_id' => $branchId, 'user_id' => $request->user()->id, 'status' => 'open',
            'opened_at' => now(), 'opening_float' => round((float) $data['opening_float'], 2),
        ]);

        return redirect()->route('pos')->with('ok', 'Cash drawer opened with a float of '.money($data['opening_float']).'.');
    }

    public function close(Request $request, CashDrawer $drawer)
    {
        $user = $request->user();
        abort_unless($drawer->branch_id === app('currentBranch')->id && ($drawer->user_id === $user->id || $user->isAdmin()), 404);
        abort_if($drawer->status !== 'open', 422, 'This drawer is already closed.');
        $data = $request->validate(['counted' => 'required|numeric|min:0|max:99999999', 'note' => 'nullable|string|max:200']);

        DB::transaction(function () use ($drawer, $data, $user) {
            $s = $this->summary($drawer);
            $counted = round((float) $data['counted'], 2);
            $diff = round($counted - $s['expected'], 2);
            $drawer->update([
                'status' => 'closed', 'closed_at' => now(), 'expected' => $s['expected'], 'counted' => $counted,
                'difference' => $diff, 'summary' => $s['lines'], 'note' => $data['note'] ?? null,
            ]);
            if ($diff != 0) {
                CashEntry::create([
                    'branch_id' => $drawer->branch_id, 'user_id' => $user->id, 'entry_date' => now()->toDateString(),
                    'direction' => $diff > 0 ? 'in' : 'out', 'type' => $diff > 0 ? 'drawer_over' : 'drawer_short',
                    'amount' => abs($diff), 'method' => 'cash', 'ref_no' => 'DRAWER-'.$drawer->id,
                    'note' => 'Drawer of '.$drawer->user()->value('name').' closed '.($diff > 0 ? 'over' : 'short'),
                ]);
            }
        });

        $drawer->refresh();

        return redirect()->route('drawer.index')->with('ok', 'Drawer closed. Expected '.money($drawer->expected).', counted '.money($drawer->counted)
            .($drawer->difference == 0 ? ' – balanced.' : ' – '.($drawer->difference > 0 ? 'over ' : 'short ').money(abs($drawer->difference)).'.'));
    }

    private function openDrawer(int $branchId, int $userId): ?CashDrawer
    {
        return CashDrawer::where('branch_id', $branchId)->where('user_id', $userId)->where('status', 'open')->latest('id')->first();
    }

    /**
     * Cash the cashier took in / paid out since the drawer was opened.
     *
     * @return array{expected: float, lines: array<int, array{label: string, amount: float}>}
     */
    public function summary(CashDrawer $d): array
    {
        $from = $d->opened_at;
        $to = $d->closed_at ?? now();
        $mine = fn ($table, $col = 'created_at') => DB::table($table)->where('branch_id', $d->branch_id)
            ->where('user_id', $d->user_id)->whereBetween($col, [$from, $to]);

        $lines = [
            ['label' => 'Opening float', 'amount' => (float) $d->opening_float],
            ['label' => 'Cash sales', 'amount' => (float) $mine('sales')->where('status', 'completed')->sum('cash_amount')],
            ['label' => 'Customer payments (cash)', 'amount' => (float) $mine('customer_payments')->where('method', 'cash')->sum('amount')],
            ['label' => 'Supplier refunds (cash)', 'amount' => (float) $mine('purchase_returns')->where('refund_method', 'cash')->sum('total')],
            ['label' => 'Other cash in', 'amount' => (float) $mine('cash_entries')->where('direction', 'in')->where('method', 'cash')->whereNotIn('type', ['drawer_over'])->sum('amount')],
            ['label' => 'Sales return refunds', 'amount' => -(float) $mine('sale_returns')->where('refund_method', 'cash')->sum('total')],
            ['label' => 'Supplier payments (cash)', 'amount' => -(float) $mine('supplier_payments')->where('method', 'cash')->sum('amount')],
            ['label' => 'GRNs paid in cash', 'amount' => -(float) $mine('purchases')->where('payment_method', 'cash')->sum('paid')],
            ['label' => 'Expenses & other cash out', 'amount' => -(float) $mine('cash_entries')->where('direction', 'out')->where('method', 'cash')->whereNotIn('type', ['drawer_short'])->sum('amount')],
        ];
        $lines = array_map(fn ($l) => ['label' => $l['label'], 'amount' => round($l['amount'], 2)], $lines);

        return [
            'expected' => round(array_sum(array_column($lines, 'amount')), 2),
            'lines' => $lines,
            'bills' => $mine('sales')->where('status', 'completed')->count(),
            'card' => round((float) $mine('sales')->where('status', 'completed')->sum('card_amount'), 2),
            'bank' => round((float) $mine('sales')->where('status', 'completed')->sum('bank_amount'), 2),
        ];
    }
}
