@extends('layouts.app')
@section('title', 'Sales Return')

@section('content')
<div class="page-head">
    <a href="{{ route('pos') }}" class="btn btn-ghost" title="Back to POS"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Sales Return · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn" href="{{ route('returns.index') }}"><i class="fa-solid fa-list"></i> Return history</a>
</div>

<div class="card card-pad">
    <form class="filters" method="get" action="{{ route('returns.create') }}" style="margin:0">
        <div><label class="lbl">Bill number</label>
            <input class="input" name="bill" value="{{ old('bill', $sale->bill_no ?? request('bill')) }}" placeholder="e.g. {{ $currentBranch->code }}-000125 or 125" autofocus style="min-width:240px"></div>
        <button class="btn btn-primary"><i class="fa-solid fa-magnifying-glass"></i> Find bill</button>
    </form>
</div>

@if ($sale)
    <div class="stats">
        <div class="stat"><small>Bill</small><b style="font-size:17px">{{ $sale->bill_no }}
            {!! $sale->status === 'void' ? '<span class="badge badge-red">Void</span>' : '' !!}</b></div>
        <div class="stat"><small>Date</small><b style="font-size:17px">{{ $sale->created_at->format('Y-m-d h:i A') }}</b></div>
        <div class="stat"><small>Customer</small><b style="font-size:17px">{{ $sale->customer->name ?? 'Walk-in Customer' }}</b></div>
        <div class="stat"><small>Bill total · {{ ucfirst($sale->payment_method) }}</small><b style="font-size:17px">{{ money($sale->total) }}</b></div>
    </div>

    @if ($sale->status !== 'completed')
        <div class="alert alert-err"><i class="fa-solid fa-ban"></i> This bill is void – its items are already back in stock.</div>
    @elseif ($lines->sum('left') <= 0)
        <div class="alert alert-ok"><i class="fa-solid fa-circle-check"></i> Every item on this bill has already been returned.</div>
    @else
        <form method="post" action="{{ route('returns.store') }}" id="retForm" data-factor="{{ $factor }}"
              data-confirm="Save this return? Stock will be added back and the refund recorded.">
            @csrf
            <input type="hidden" name="sale_id" value="{{ $sale->id }}">
            <div class="card">
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr>
                            <th>#</th><th>Item</th><th class="num">Price</th><th class="num">Sold</th><th class="num">Returned</th>
                            <th class="num">Can return</th><th class="num" style="width:150px">Return qty</th><th class="num">Value</th>
                        </tr></thead>
                        <tbody>
                        @foreach ($lines as $i => $l)
                            <tr>
                                <td>{{ $i + 1 }}</td>
                                <td>{{ $l->name }}</td>
                                <td class="num">{{ money($l->unit_price) }}</td>
                                <td class="num">{{ qty($l->qty) }} <small class="muted">{{ $l->unit }}</small></td>
                                <td class="num">{!! $l->returned > 0 ? '<span class="badge badge-amber">'.qty($l->returned).'</span>' : '<span class="muted">—</span>' !!}</td>
                                <td class="num"><b>{{ qty($l->left) }}</b></td>
                                <td class="num" style="white-space:nowrap">
                                    @if ($l->left > 0)
                                        <input class="input ret-qty" type="number" name="qty[{{ $l->id }}]" min="0" max="{{ $l->left }}" step="any"
                                               value="{{ old('qty.'.$l->id) }}" data-price="{{ $l->unit_price }}" placeholder="0" style="width:80px;text-align:right">
                                        <button type="button" class="btn btn-sm btn-ghost ret-all" data-left="{{ $l->left }}" title="Return all">All</button>
                                    @else <span class="muted">—</span> @endif
                                </td>
                                <td class="num ret-val">0.00</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                            <tr><td colspan="7" class="num">Items value</td><td class="num" id="retSub">0.00</td></tr>
                            @if (abs($factor - 1) > 0.00001)
                                <tr><td colspan="7" class="num muted">Bill discount / {{ $settings['tax_label'] }} applied ({{ qty(($factor - 1) * 100, 2) }}%)</td><td class="num muted" id="retAdj">0.00</td></tr>
                            @endif
                            <tr><td colspan="7" class="num"><b>Refund amount ({{ $settings['currency'] }})</b></td><td class="num"><b id="retTotal" style="font-size:17px">0.00</b></td></tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="card card-pad">
                <div class="filters" style="margin:0;align-items:flex-end">
                    <div><label class="lbl">Refund</label>
                        <select class="input" name="refund_method">
                            <option value="cash" @selected(old('refund_method', $sale->payment_method === 'credit' ? 'credit' : 'cash') === 'cash')>Cash refund (cash out of the till)</option>
                            @if ($sale->customer_id)
                                <option value="credit" @selected(old('refund_method', $sale->payment_method === 'credit' ? 'credit' : 'cash') === 'credit')>Credit to customer account ({{ $sale->customer->name }})</option>
                            @endif
                        </select></div>
                    <div style="flex:1;min-width:240px"><label class="lbl">Reason</label>
                        <input class="input" name="reason" maxlength="200" value="{{ old('reason') }}" placeholder="e.g. Damaged, wrong size, not needed..." style="width:100%"></div>
                    <button class="btn btn-success" id="retSave" disabled style="height:42px;min-width:180px"><i class="fa-solid fa-rotate-left"></i> Save Return</button>
                </div>
            </div>
        </form>
    @endif

    @if ($sale->returns->isNotEmpty())
        <div class="card">
            <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Earlier returns of this bill</h3></div>
            <table class="table">
                <thead><tr><th>Return No</th><th>Date</th><th>By</th><th>Refund</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody>
                @foreach ($sale->returns as $r)
                    <tr>
                        <td><b>{{ $r->return_no }}</b></td>
                        <td>{{ $r->created_at->format('Y-m-d h:i A') }}</td>
                        <td>{{ $r->user->name }}</td>
                        <td>{{ $r->refund_method === 'cash' ? 'Cash' : 'Customer account' }}</td>
                        <td class="num">{{ money($r->total) }}</td>
                        <td style="text-align:right"><a class="btn btn-sm" href="{{ route('returns.show', $r) }}"><i class="fa-solid fa-eye"></i></a></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endif

<script>
(function () {
    const f = document.getElementById('retForm');
    if (!f) return;
    const factor = parseFloat(f.dataset.factor) || 1;
    const fmt = n => n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const inputs = [...f.querySelectorAll('.ret-qty')];

    function recalc() {
        let sub = 0, any = false;
        inputs.forEach(i => {
            let q = parseFloat(i.value) || 0;
            const max = parseFloat(i.max);
            if (q > max) { q = max; i.value = max; }
            if (q < 0) { q = 0; i.value = ''; }
            const v = Math.round(q * parseFloat(i.dataset.price) * 100) / 100;
            i.closest('tr').querySelector('.ret-val').textContent = fmt(v);
            sub += v;
            if (q > 0) any = true;
        });
        const total = Math.round(sub * factor * 100) / 100;
        document.getElementById('retSub').textContent = fmt(sub);
        const adj = document.getElementById('retAdj');
        if (adj) adj.textContent = fmt(total - sub);
        document.getElementById('retTotal').textContent = fmt(total);
        document.getElementById('retSave').disabled = !any;
    }

    inputs.forEach(i => i.addEventListener('input', recalc));
    f.querySelectorAll('.ret-all').forEach(b => b.addEventListener('click', () => {
        b.previousElementSibling.value = b.dataset.left;
        recalc();
    }));
    recalc();
})();
</script>
@endsection
