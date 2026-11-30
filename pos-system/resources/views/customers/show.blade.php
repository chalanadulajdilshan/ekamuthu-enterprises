@extends('layouts.app')
@section('title', $customer->name)

@section('content')
<div class="page-head">
    <a href="{{ route('customers.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>{{ $customer->name }}</h2>
    <div class="spacer"></div>
    <button class="btn" data-open="mEditC"><i class="fa-solid fa-pen"></i> Edit</button>
    @if ($customer->balance > 0)
        <button class="btn btn-success" data-open="mPayC"><i class="fa-solid fa-hand-holding-dollar"></i> Receive Payment</button>
    @endif
</div>

<div class="stats">
    <div class="stat"><small>Phone</small><b style="font-size:17px">{{ $customer->phone ?: '—' }}</b></div>
    <div class="stat"><small>Outstanding</small><b style="color:{{ $customer->balance > 0 ? 'var(--amber-600)' : 'inherit' }}">{{ $settings['currency'] }} {{ money($customer->balance) }}</b></div>
    <div class="stat"><small>Credit limit</small><b>{{ $customer->credit_limit > 0 ? money($customer->credit_limit) : 'No limit' }}</b></div>
</div>

<div class="grid-2" style="gap:16px;align-items:start">
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Bills</h3></div>
        <table class="table">
            <thead><tr><th>Bill</th><th>Date</th><th>Method</th><th class="num">Total</th></tr></thead>
            <tbody>
            @forelse ($sales as $s)
                <tr>
                    <td>@if (auth()->user()->isAdmin())<a href="{{ route('reports.bill', $s->id) }}">{{ $s->bill_no }}</a>@else {{ $s->bill_no }} @endif
                        @if ($s->status === 'void')<span class="badge badge-red">Void</span>@endif</td>
                    <td>{{ \Carbon\Carbon::parse($s->created_at)->format('Y-m-d') }}</td>
                    <td>{{ ucfirst($s->payment_method) }}</td>
                    <td class="num">{{ money($s->total) }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty">No bills.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $sales->links() }}
    </div>
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Payments received</h3></div>
        <table class="table">
            <thead><tr><th>Date</th><th>Method</th><th>Note</th><th class="num">Amount</th></tr></thead>
            <tbody>
            @forelse ($payments as $p)
                <tr><td>{{ $p->created_at->format('Y-m-d') }}</td><td>{{ ucfirst($p->method) }}</td><td>{{ trim($p->ref_no.' '.$p->note) }}</td><td class="num">{{ money($p->amount) }}</td></tr>
            @empty
                <tr><td colspan="4" class="empty">No payments.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@include('customers._form', ['id' => 'mEditC', 'title' => 'Edit Customer', 'action' => route('customers.update', $customer), 'verb' => 'PUT', 'c' => $customer])

<div class="modal-bg" id="mPayC">
    <div class="modal">
        <form method="post" action="{{ route('customers.payment', $customer) }}">
            @csrf
            <div class="modal-head"><h3>Receive Payment</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="grid-2">
                    <div class="field"><label class="lbl">Amount *</label><input class="input" type="number" step="0.01" min="0.01" name="amount" value="{{ $customer->balance }}" required></div>
                    <div class="field"><label class="lbl">Method</label><select class="input" name="method"><option value="cash">Cash</option><option value="card">Card</option><option value="bank">Bank transfer</option><option value="cheque">Cheque</option></select></div>
                </div>
                <div class="grid-2">
                    <div class="field"><label class="lbl">To bank account <small class="muted">(card / bank / cheque)</small></label>
                        <select class="input" name="bank_account_id"><option value="">Default account</option>@foreach ($banks as $b)<option value="{{ $b->id }}">{{ $b->label() }}</option>@endforeach</select></div>
                    <div class="field"><label class="lbl">Cheque / ref no</label><input class="input" name="ref_no" maxlength="60"></div>
                </div>
                <div class="field"><label class="lbl">Note</label><input class="input" name="note" maxlength="200"></div>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-success">Save Payment</button></div>
        </form>
    </div>
</div>
@endsection
