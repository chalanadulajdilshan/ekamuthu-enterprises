<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\CashEntry;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Bank accounts and a bank book per account, with a running balance.
 *
 * Read from where they are recorded (nothing is entered twice):
 *  IN : card + bank transfer parts of POS bills (default account), customer payments by
 *       card / bank / cheque, cash deposited (cash book "Bank deposit")
 *  OUT: voided card / bank bills, supplier payments and GRNs paid by bank / cheque / card,
 *       expenses paid by bank / card, cash withdrawn (cash book "Bank withdrawal")
 *  Plus manual bank transactions: charges, interest, transfers, other.
 * Rows with no account chosen belong to the default account.
 */
class BankController extends Controller
{
    public function index(Request $request)
    {
        $accounts = BankAccount::orderByDesc('is_active')->orderByDesc('is_default')->orderBy('name')->get();
        $defaultId = BankAccount::defaultId();
        foreach ($accounts as $a) {
            $a->balance = round((float) $a->opening_balance + (float) DB::query()->fromSub($this->movements($a->id, $a->id === $defaultId), 'x')
                ->selectRaw('COALESCE(SUM(cin), 0) - COALESCE(SUM(cout), 0) AS b')->value('b'), 2);
        }

        $account = $accounts->firstWhere('id', (int) $request->input('account')) ?? $accounts->firstWhere('id', $defaultId);
        $data = ['accounts' => $accounts, 'account' => $account, 'defaultId' => $defaultId, 'types' => BankTransaction::TYPES];

        if ($account) {
            $today = now()->toDateString();
            $from = $request->filled('from') ? Carbon::parse($request->from)->toDateString() : now()->startOfMonth()->toDateString();
            $to = $request->filled('to') ? Carbon::parse($request->to)->toDateString() : $today;
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }
            $mov = fn () => DB::query()->fromSub($this->movements($account->id, $account->id === $defaultId), 'x');
            $opening = round((float) $account->opening_balance + (float) $mov()->where('d', '<', $from)
                ->selectRaw('COALESCE(SUM(cin), 0) - COALESCE(SUM(cout), 0) AS b')->value('b'), 2);
            $rows = $mov()->whereBetween('d', [$from, $to])->orderBy('d')->orderBy('t')->get();
            $bal = $opening;
            foreach ($rows as $r) {
                $bal = round($bal + (float) $r->cin - (float) $r->cout, 2);
                $r->balance = $bal;
            }
            $data += ['range' => [$from, $to], 'opening' => $opening, 'rows' => $rows, 'closing' => $bal,
                'totalIn' => (float) $rows->sum('cin'), 'totalOut' => (float) $rows->sum('cout')];
        }

        return view('bank.index', $data);
    }

    public function storeAccount(Request $request)
    {
        $data = $this->accountData($request);
        DB::transaction(function () use ($data) {
            if ($data['is_default'] || ! BankAccount::exists()) {
                BankAccount::query()->update(['is_default' => false]);
                $data['is_default'] = true;
            }
            BankAccount::create($data);
        });

        return back()->with('ok', 'Bank account added.');
    }

    public function updateAccount(Request $request, BankAccount $account)
    {
        $data = $this->accountData($request);
        DB::transaction(function () use ($data, $account) {
            if ($data['is_default']) {
                BankAccount::where('id', '<>', $account->id)->update(['is_default' => false]);
            }
            $account->update($data);
        });

        return back()->with('ok', 'Bank account updated.');
    }

    /**
     * kind = deposit (cash -> bank) | withdrawal (bank -> cash): one cash book entry that the
     *        bank book also reads, so both books move together.
     * kind = other: a manual bank-only transaction (charges, interest, transfer ...).
     */
    public function storeTransaction(Request $request)
    {
        $data = $request->validate([
            'bank_account_id' => 'required|exists:bank_accounts,id',
            'kind' => 'required|in:deposit,withdrawal,other',
            'type' => 'nullable|required_if:kind,other|in:'.implode(',', array_keys(BankTransaction::TYPES)),
            'amount' => 'required|numeric|gt:0|max:999999999',
            'txn_date' => 'required|date|before_or_equal:today',
            'ref_no' => 'nullable|string|max:60',
            'note' => 'nullable|string|max:200',
        ]);
        $base = ['branch_id' => app('currentBranch')->id, 'user_id' => $request->user()->id, 'amount' => round((float) $data['amount'], 2),
            'ref_no' => $data['ref_no'] ?? null, 'note' => $data['note'] ?? null];

        if ($data['kind'] === 'other') {
            BankTransaction::create($base + ['bank_account_id' => $data['bank_account_id'], 'txn_date' => $data['txn_date'],
                'type' => $data['type'], 'direction' => BankTransaction::TYPES[$data['type']][1]]);
        } else {
            CashEntry::create($base + ['bank_account_id' => $data['bank_account_id'], 'entry_date' => $data['txn_date'],
                'type' => $data['kind'], 'direction' => $data['kind'] === 'deposit' ? 'out' : 'in', 'method' => 'cash']);
        }

        return back()->with('ok', 'Bank transaction recorded.');
    }

    public function destroyTransaction(BankTransaction $txn)
    {
        $txn->delete();

        return back()->with('ok', 'Bank transaction deleted.');
    }

    private function accountData(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'bank_name' => 'nullable|string|max:80',
            'account_no' => 'nullable|string|max:40',
            'opening_balance' => 'nullable|numeric',
            'opening_date' => 'nullable|date',
        ]);
        $data['opening_balance'] = (float) ($data['opening_balance'] ?? 0);
        $data['is_default'] = $request->boolean('is_default');
        $data['is_active'] = $request->boolean('is_active', true);

        return $data;
    }

    /** UNION of every movement of one bank account. Columns: d, t, kind, ref, ref_id, descr, cin, cout. */
    private function movements(int $accountId, bool $isDefault)
    {
        // Rows with this account, or with no account when this is the default account.
        $acct = function ($q, string $col) use ($accountId, $isDefault) {
            $q->where(fn ($w) => $isDefault ? $w->where($col, $accountId)->orWhereNull($col) : $w->where($col, $accountId));
        };
        $p = fn ($a) => px($a);

        $q = DB::table('bank_transactions')->where('bank_account_id', $accountId)
            ->selectRaw("txn_date AS d, created_at AS t, CONCAT('txn:', type) AS kind, ref_no AS ref, id AS ref_id, note AS descr,
                CASE WHEN direction = 'in' THEN amount ELSE 0 END AS cin, CASE WHEN direction = 'out' THEN amount ELSE 0 END AS cout");

        $cash = DB::table('cash_entries')->whereIn('type', ['deposit', 'withdrawal'])->tap(fn ($q) => $acct($q, 'bank_account_id'))
            ->selectRaw("entry_date AS d, created_at AS t, CONCAT('cash:', type) AS kind, ref_no AS ref, id AS ref_id, note AS descr,
                CASE WHEN type = 'deposit' THEN amount ELSE 0 END AS cin, CASE WHEN type = 'withdrawal' THEN amount ELSE 0 END AS cout");
        $q->unionAll($cash);

        $exp = DB::table('cash_entries')->whereIn('method', ['bank', 'card'])->tap(fn ($q) => $acct($q, 'bank_account_id'))
            ->selectRaw("entry_date AS d, created_at AS t, 'expense' AS kind, ref_no AS ref, id AS ref_id, CONCAT_WS(' - ', category, note) AS descr, 0 AS cin, amount AS cout");
        $q->unionAll($exp);

        $cust = DB::table('customer_payments as cp')->join('customers as c', 'c.id', '=', 'cp.customer_id')
            ->whereIn('cp.method', ['card', 'bank', 'cheque'])->tap(fn ($q) => $acct($q, 'cp.bank_account_id'))
            ->selectRaw("DATE({$p('cp')}.created_at) AS d, {$p('cp')}.created_at AS t, 'customer' AS kind, {$p('cp')}.ref_no AS ref,
                {$p('cp')}.customer_id AS ref_id, CONCAT({$p('c')}.name, ' (', {$p('cp')}.method, ')') AS descr, {$p('cp')}.amount AS cin, 0 AS cout");
        $q->unionAll($cust);

        $sup = DB::table('supplier_payments as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->whereIn('sp.method', ['card', 'bank', 'cheque'])->tap(fn ($q) => $acct($q, 'sp.bank_account_id'))
            ->selectRaw("DATE({$p('sp')}.created_at) AS d, {$p('sp')}.created_at AS t, 'supplier' AS kind, {$p('sp')}.ref_no AS ref,
                {$p('sp')}.supplier_id AS ref_id, CONCAT({$p('s')}.name, ' (', {$p('sp')}.method, ')') AS descr, 0 AS cin, {$p('sp')}.amount AS cout");
        $q->unionAll($sup);

        $grn = DB::table('purchases as pu')->join('suppliers as s', 's.id', '=', 'pu.supplier_id')
            ->where('pu.paid', '>', 0)->where('pu.payment_method', '<>', 'cash')->tap(fn ($q) => $acct($q, 'pu.bank_account_id'))
            ->selectRaw("{$p('pu')}.purchase_date AS d, {$p('pu')}.created_at AS t, 'purchase' AS kind, {$p('pu')}.ref_no AS ref,
                {$p('pu')}.id AS ref_id, {$p('s')}.name AS descr, 0 AS cin, {$p('pu')}.paid AS cout");
        $q->unionAll($grn);

        if ($isDefault) {
            $sales = DB::table('sales')->whereRaw('card_amount + bank_amount > 0')->groupBy('sale_date')
                ->selectRaw("sale_date AS d, MAX(created_at) AS t, 'sales' AS kind, NULL AS ref, 0 AS ref_id,
                    CONCAT(COUNT(*), ' bill(s) · card ', FORMAT(SUM(card_amount), 2), ' · bank ', FORMAT(SUM(bank_amount), 2)) AS descr,
                    SUM(card_amount + bank_amount) AS cin, 0 AS cout");
            $voids = DB::table('sales')->where('status', 'void')->whereRaw('card_amount + bank_amount > 0')->groupByRaw('DATE(updated_at)')
                ->selectRaw("DATE(updated_at) AS d, MAX(updated_at) AS t, 'void' AS kind, NULL AS ref, 0 AS ref_id,
                    GROUP_CONCAT(bill_no ORDER BY id SEPARATOR ', ') AS descr, 0 AS cin, SUM(card_amount + bank_amount) AS cout");
            $q->unionAll($sales)->unionAll($voids);
        }

        return $q;
    }
}
