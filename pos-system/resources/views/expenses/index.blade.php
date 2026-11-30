@extends('layouts.app')
@section('title', 'Business Expenses')

@php $isAdmin = auth()->user()->isAdmin(); @endphp

@section('content')
<div class="page-head">
    <h2>Business Expenses · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    @if ($isAdmin)<button class="btn" data-open="mCats"><i class="fa-solid fa-tags"></i> Categories</button>@endif
    <button class="btn btn-danger" data-open="mExpense"><i class="fa-solid fa-circle-minus"></i> Add Expense</button>
</div>

@component('reports._range', ['range' => $range])
    <select class="input" name="category">
        <option value="">All categories</option>
        @foreach ($categories as $c)<option @selected(request('category') === $c->name)>{{ $c->name }}</option>@endforeach
        <option value="-" @selected(request('category') === '-')>(No category)</option>
    </select>
@endcomponent

<div class="stats">
    <div class="stat"><small>Total expenses · {{ $settings['currency'] }}</small><b style="color:var(--red-600)">{{ money($total) }}</b></div>
    @foreach (['cash' => 'Paid in cash', 'bank' => 'Paid by bank', 'card' => 'Paid by card'] as $m => $l)
        @if (isset($byMethod[$m]))<div class="stat"><small>{{ $l }}</small><b>{{ money($byMethod[$m]) }}</b></div>@endif
    @endforeach
</div>

<div class="grid-2" style="gap:16px;align-items:start;grid-template-columns:1fr 2fr">
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">By category</h3></div>
        @php $max = max(1, (float) $byCategory->max('amount')); @endphp
        <table class="table">
            <tbody>
            @forelse ($byCategory as $c)
                <tr>
                    <td>{{ $c->category ?: '(No category)' }}<div style="height:6px;border-radius:3px;background:var(--red-600);opacity:.7;margin-top:5px;width:{{ round($c->amount / $max * 100, 1) }}%"></div></td>
                    <td class="num">{{ money($c->amount) }}<br><small class="muted">{{ $total > 0 ? round($c->amount / $total * 100, 1) : 0 }}%</small></td>
                </tr>
            @empty
                <tr><td class="empty">No expenses.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Date</th><th>Category</th><th>Note</th><th>Paid by</th><th class="num">Amount</th>@if ($isAdmin)<th></th>@endif</tr></thead>
                <tbody>
                @forelse ($rows as $r)
                    <tr>
                        <td>{{ $r->entry_date }}</td>
                        <td><b>{{ $r->category ?: '—' }}</b></td>
                        <td>{{ $r->note }}@if ($r->ref_no)<br><small class="muted">Ref {{ $r->ref_no }}</small>@endif</td>
                        <td>{{ ucfirst($r->method) }}{{ $r->bank ? ' · '.$r->bank : '' }}<br><small class="muted">{{ $r->user_name }}</small></td>
                        <td class="num"><b>{{ money($r->amount) }}</b></td>
                        @if ($isAdmin)
                            <td><form method="post" action="{{ route('expenses.destroy', $r->id) }}" data-confirm="Delete this expense?">@csrf @method('DELETE')<button class="btn btn-sm btn-ghost" title="Delete"><i class="fa-solid fa-trash" style="color:var(--red-600)"></i></button></form></td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="6" class="empty">No expenses in this period.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $rows->links() }}
    </div>
</div>

<div class="modal-bg" id="mExpense">
    <div class="modal">
        <form method="post" action="{{ route('expenses.store') }}">
            @csrf
            <div class="modal-head"><h3>Add Expense</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="grid-2">
                    <div class="field"><label class="lbl">Category *</label>
                        <select class="input" name="category" required>@foreach ($categories->where('is_active', true) as $c)<option>{{ $c->name }}</option>@endforeach</select></div>
                    <div class="field"><label class="lbl">Amount *</label><input class="input" type="number" step="0.01" min="0.01" name="amount" required></div>
                    <div class="field"><label class="lbl">Date *</label><input class="input" type="date" name="entry_date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required></div>
                    <div class="field"><label class="lbl">Paid by *</label>
                        <select class="input" name="method" id="expMethod"><option value="cash">Cash (from the drawer / cash book)</option><option value="bank">Bank transfer / cheque</option><option value="card">Card</option></select></div>
                </div>
                <div class="grid-2 hidden" id="expBank">
                    <div class="field"><label class="lbl">Bank account</label>
                        <select class="input" name="bank_account_id"><option value="">Default account</option>@foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->label() }}</option>@endforeach</select></div>
                    <div class="field"><label class="lbl">Cheque / ref no</label><input class="input" name="ref_no" maxlength="60"></div>
                </div>
                <div class="field"><label class="lbl">Note</label><input class="input" name="note" maxlength="200" placeholder="e.g. CEB bill for November"></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-danger">Save Expense</button></div>
        </form>
    </div>
</div>

@if ($isAdmin)
<div class="modal-bg" id="mCats">
    <div class="modal">
        <div class="modal-head"><h3>Expense Categories</h3><button type="button" class="x" data-close>&times;</button></div>
        <div class="modal-body">
            <form method="post" action="{{ route('expenses.categories.store') }}" class="filters">
                @csrf
                <input class="input" name="name" maxlength="60" placeholder="New category" required>
                <button class="btn btn-primary">Add</button>
            </form>
            <table class="table">
                @foreach ($categories as $c)
                    <tr><td>{{ $c->name }}</td><td style="text-align:right">
                        <form method="post" action="{{ route('expenses.categories.toggle', $c) }}">@csrf
                            <button class="btn btn-sm">{{ $c->is_active ? 'Hide' : 'Show' }}</button></form></td></tr>
                @endforeach
            </table>
        </div>
    </div>
</div>
@endif
@endsection

@push('scripts')
<script>
    document.getElementById('expMethod').addEventListener('change', (e) => document.getElementById('expBank').classList.toggle('hidden', e.target.value === 'cash'));
</script>
@endpush
