@extends('layouts.app')
@section('title', 'Bank')

@php
    $kinds = [
        'sales' => ['Card / bank sales', 'badge-green'], 'void' => ['Voided bills', 'badge-red'],
        'customer' => ['Customer payment', 'badge-blue'], 'supplier' => ['Supplier payment', 'badge-amber'],
        'purchase' => ['GRN paid', 'badge-amber'], 'expense' => ['Expense', 'badge-red'],
        'cash:deposit' => ['Cash deposited', 'badge-green'], 'cash:withdrawal' => ['Cash withdrawn', 'badge-red'],
    ];
@endphp

@section('content')
<div class="page-head">
    <h2>Bank Transactions</h2>
    <div class="spacer"></div>
    <button class="btn" data-open="mAccount"><i class="fa-solid fa-building-columns"></i> Add bank account</button>
    @if ($account)
        <button class="btn btn-success" data-open="mDeposit"><i class="fa-solid fa-arrow-right-to-bracket"></i> Deposit cash</button>
        <button class="btn btn-danger" data-open="mWithdraw"><i class="fa-solid fa-arrow-right-from-bracket"></i> Withdraw cash</button>
        <button class="btn btn-primary" data-open="mTxn"><i class="fa-solid fa-plus"></i> Other transaction</button>
    @endif
</div>

@if ($accounts->isEmpty())
    <div class="card card-pad empty"><i class="fa-solid fa-building-columns"></i>Add your bank account to start. Card and bank-transfer sales will be shown in it.</div>
@else
    <div class="stats">
        @foreach ($accounts as $a)
            <a class="stat" href="?account={{ $a->id }}" style="{{ $account && $account->id === $a->id ? 'outline:2px solid var(--blue-600)' : '' }}{{ $a->is_active ? '' : ';opacity:.55' }}">
                <small>{{ $a->name }}{{ $a->account_no ? ' · '.$a->account_no : '' }}{{ $a->id === $defaultId ? ' · default' : '' }}</small>
                <b style="color:{{ $a->balance < 0 ? 'var(--red-600)' : 'var(--blue-600)' }}">{{ money($a->balance) }}</b>
            </a>
        @endforeach
    </div>
@endif

@if ($account)
    <div class="page-head" style="margin-top:4px">
        <h3 style="margin:0">{{ $account->label() }}{{ $account->bank_name ? ' · '.$account->bank_name : '' }}</h3>
        <button class="btn btn-sm" data-edit="mAccountEdit" data-action="{{ route('bank.accounts.update', $account) }}"
                data-json="{{ json_encode($account->only(['name', 'bank_name', 'account_no', 'opening_balance', 'is_default', 'is_active']) + ['opening_date' => $account->opening_date?->toDateString()]) }}"><i class="fa-solid fa-pen"></i></button>
    </div>
    <form class="filters" method="get">
        <input type="hidden" name="account" value="{{ $account->id }}">
        <div><label class="lbl">From</label><input class="input" type="date" name="from" value="{{ $range[0] }}"></div>
        <div><label class="lbl">To</label><input class="input" type="date" name="to" value="{{ $range[1] }}"></div>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button>
    </form>

    <div class="stats">
        <div class="stat"><small>Opening ({{ $range[0] }})</small><b>{{ money($opening) }}</b></div>
        <div class="stat"><small>Money in</small><b style="color:var(--green-600)">{{ money($totalIn) }}</b></div>
        <div class="stat"><small>Money out</small><b style="color:var(--red-600)">{{ money($totalOut) }}</b></div>
        <div class="stat"><small>Closing ({{ $range[1] }})</small><b style="color:var(--blue-600)">{{ money($closing) }}</b></div>
    </div>

    <div class="card">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Date</th><th>Type</th><th>Ref</th><th>Description</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th><th></th></tr></thead>
                <tbody>
                <tr><td>{{ $range[0] }}</td><td><span class="badge badge-gray">Opening</span></td><td></td><td class="muted">Balance brought forward</td><td></td><td></td><td class="num"><b>{{ money($opening) }}</b></td><td></td></tr>
                @forelse ($rows as $r)
                    @php
                        $isTxn = str_starts_with($r->kind, 'txn:');
                        [$label, $badge] = $isTxn
                            ? [$types[substr($r->kind, 4)][0] ?? 'Bank', ($types[substr($r->kind, 4)][1] ?? 'out') === 'in' ? 'badge-green' : 'badge-red']
                            : ($kinds[$r->kind] ?? [ucfirst($r->kind), 'badge-gray']);
                    @endphp
                    <tr>
                        <td>{{ $r->d }}</td>
                        <td><span class="badge {{ $badge }}">{{ $label }}</span></td>
                        <td>@if ($r->kind === 'purchase')<a href="{{ route('purchases.show', $r->ref_id) }}">{{ $r->ref }}</a>@else{{ $r->ref }}@endif</td>
                        <td>
                            @if ($r->kind === 'sales')<a href="{{ route('reports.bills', ['from' => $r->d, 'to' => $r->d]) }}">{{ $r->descr }}</a>
                            @elseif ($r->kind === 'customer')<a href="{{ route('customers.show', $r->ref_id) }}">{{ $r->descr }}</a>
                            @elseif ($r->kind === 'supplier')<a href="{{ route('suppliers.show', $r->ref_id) }}">{{ $r->descr }}</a>
                            @else{{ $r->descr }}@endif
                        </td>
                        <td class="num">{{ (float) $r->cin ? money($r->cin) : '' }}</td>
                        <td class="num">{{ (float) $r->cout ? money($r->cout) : '' }}</td>
                        <td class="num"><b>{{ money($r->balance) }}</b></td>
                        <td>@if ($isTxn)
                            <form method="post" action="{{ route('bank.transactions.destroy', $r->ref_id) }}" data-confirm="Delete this bank transaction?">@csrf @method('DELETE')
                                <button class="btn btn-sm btn-ghost"><i class="fa-solid fa-trash" style="color:var(--red-600)"></i></button></form>
                        @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="empty">No bank movements in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <p class="muted" style="font-size:12.5px">Card and bank-transfer parts of POS bills go to the default account. Cash deposits / withdrawals also appear in the cash book.</p>

    @foreach (['mDeposit' => ['deposit', 'Deposit cash to bank', 'btn-success'], 'mWithdraw' => ['withdrawal', 'Withdraw cash from bank', 'btn-danger'], 'mTxn' => ['other', 'Other bank transaction', 'btn-primary']] as $mid => [$kind, $title, $btn])
    <div class="modal-bg" id="{{ $mid }}">
        <div class="modal">
            <form method="post" action="{{ route('bank.transactions.store') }}">
                @csrf
                <input type="hidden" name="kind" value="{{ $kind }}">
                <div class="modal-head"><h3>{{ $title }}</h3><button type="button" class="x" data-close>&times;</button></div>
                <div class="modal-body">
                    <div class="grid-2">
                        <div class="field"><label class="lbl">Account *</label>
                            <select class="input" name="bank_account_id">@foreach ($accounts->where('is_active', true) as $a)<option value="{{ $a->id }}" @selected($a->id === $account->id)>{{ $a->label() }}</option>@endforeach</select></div>
                        @if ($kind === 'other')
                            <div class="field"><label class="lbl">Type *</label>
                                <select class="input" name="type">@foreach ($types as $k => [$l, $dir])<option value="{{ $k }}">{{ $l }} ({{ $dir === 'in' ? '+' : '−' }})</option>@endforeach</select></div>
                        @endif
                        <div class="field"><label class="lbl">Amount *</label><input class="input" type="number" step="0.01" min="0.01" name="amount" required></div>
                        <div class="field"><label class="lbl">Date *</label><input class="input" type="date" name="txn_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required></div>
                        <div class="field"><label class="lbl">Slip / ref no</label><input class="input" name="ref_no" maxlength="60"></div>
                    </div>
                    <div class="field"><label class="lbl">Note</label><input class="input" name="note" maxlength="200"></div>
                    @if ($kind !== 'other')<p class="muted" style="font-size:12.5px;margin:0">Also recorded in the cash book as {{ $kind === 'deposit' ? 'cash out' : 'cash in' }}.</p>@endif
                </div>
                <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn {{ $btn }}">Save</button></div>
            </form>
        </div>
    </div>
    @endforeach
@endif

@foreach (['mAccount' => ['Add bank account', route('bank.accounts.store'), 'POST'], 'mAccountEdit' => ['Edit bank account', '', 'PUT']] as $mid => [$title, $action, $verb])
<div class="modal-bg" id="{{ $mid }}">
    <div class="modal">
        <form method="post" action="{{ $action }}">
            @csrf @if ($verb === 'PUT') @method('PUT') @endif
            <div class="modal-head"><h3>{{ $title }}</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="grid-2">
                    <div class="field"><label class="lbl">Account name *</label><input class="input" name="name" required maxlength="80" placeholder="e.g. BOC Current"></div>
                    <div class="field"><label class="lbl">Bank</label><input class="input" name="bank_name" maxlength="80"></div>
                    <div class="field"><label class="lbl">Account no</label><input class="input" name="account_no" maxlength="40"></div>
                    <div class="field"><label class="lbl">Opening balance</label><input class="input" type="number" step="0.01" name="opening_balance" value="0"></div>
                </div>
                <input type="hidden" name="is_default" value="0">
                <label class="check"><input type="checkbox" name="is_default" value="1"> Default account (card / bank sales go here)</label><br>
                <input type="hidden" name="is_active" value="0">
                <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
@endforeach
@endsection
