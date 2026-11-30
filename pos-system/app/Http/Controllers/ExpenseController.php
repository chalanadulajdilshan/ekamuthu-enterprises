<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\CashEntry;
use App\Models\ExpenseCategory;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Business expenses. Stored as cash_entries (type 'expense', direction 'out') so cash
 * expenses show in the cash book; bank / card expenses carry method + bank account and
 * show in the bank book instead.
 */
class ExpenseController extends Controller
{
    public function index(Request $request)
    {
        $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
        $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : now()->toDateString();
        $range = $from > $to ? [$to, $from] : [$from, $to];

        $q = DB::table('cash_entries as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('bank_accounts as b', 'b.id', '=', 'e.bank_account_id')
            ->where('e.branch_id', app('currentBranch')->id)->where('e.type', 'expense')
            ->whereBetween('e.entry_date', $range);
        if ($request->filled('category')) {
            $request->input('category') === '-' ? $q->whereNull('e.category') : $q->where('e.category', $request->category);
        }

        return view('expenses.index', [
            'range' => $range,
            'total' => (float) (clone $q)->sum('e.amount'),
            'byCategory' => (clone $q)->groupBy('e.category')->selectRaw('e.category, COUNT(*) AS n, SUM('.px('e').'.amount) AS amount')->orderByDesc('amount')->get(),
            'byMethod' => (clone $q)->groupBy('e.method')->selectRaw('e.method, SUM('.px('e').'.amount) AS amount')->pluck('amount', 'method'),
            'rows' => $q->orderByDesc('e.entry_date')->orderByDesc('e.id')
                ->select('e.*', 'u.name as user_name', 'b.name as bank')->paginate(30)->withQueryString(),
            'categories' => ExpenseCategory::orderBy('name')->get(),
            'banks' => BankAccount::where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'entry_date' => 'required|date|before_or_equal:today',
            'category' => ['required', 'string', 'max:60', Rule::exists('expense_categories', 'name')],
            'amount' => 'required|numeric|gt:0|max:999999999',
            'method' => 'required|in:cash,bank,card',
            'bank_account_id' => 'nullable|exists:bank_accounts,id',
            'ref_no' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:200',
        ]);
        if ($data['method'] === 'cash') {
            $data['bank_account_id'] = null;
        }

        CashEntry::create($data + [
            'branch_id' => app('currentBranch')->id,
            'user_id' => $request->user()->id,
            'direction' => 'out',
            'type' => 'expense',
        ]);

        return back()->with('ok', "{$data['category']} expense of ".money($data['amount']).' recorded.');
    }

    public function destroy(CashEntry $entry)
    {
        abort_unless($entry->type === 'expense' && (int) $entry->branch_id === (int) app('currentBranch')->id, 404);
        $entry->delete();

        return back()->with('ok', 'Expense deleted.');
    }

    public function storeCategory(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:60|unique:expense_categories,name']);
        ExpenseCategory::create($data + ['is_active' => true]);

        return back()->with('ok', "Category {$data['name']} added.");
    }

    public function toggleCategory(ExpenseCategory $category)
    {
        $category->update(['is_active' => ! $category->is_active]);

        return back()->with('ok', "{$category->name} ".($category->is_active ? 'enabled' : 'hidden').'.');
    }
}
