@extends('layouts.app')
@section('title', $supplier->name)

@section('content')
<div class="page-head">
    <a href="{{ route('suppliers.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>{{ $supplier->name }}</h2>
    <div class="spacer"></div>
    <button class="btn" data-open="mEditS"><i class="fa-solid fa-pen"></i> Edit</button>
    <a class="btn" href="{{ route('purchase-orders.create', ['supplier' => $supplier->id]) }}"><i class="fa-solid fa-file-signature"></i> New PO</a>
    <a class="btn" href="{{ route('purchase-returns.create', ['supplier' => $supplier->id]) }}"><i class="fa-solid fa-rotate-left"></i> Return goods</a>
    @if ($supplier->balance > 0)
        <button class="btn btn-success" data-open="mPayS"><i class="fa-solid fa-money-bill-transfer"></i> Pay Supplier</button>
    @endif
</div>

<div class="stats">
    <div class="stat"><small>Contact</small><b style="font-size:17px">{{ $supplier->contact_person ?: '—' }} {{ $supplier->phone }}</b></div>
    <div class="stat"><small>We owe</small><b style="color:{{ $supplier->balance > 0 ? 'var(--amber-600)' : 'inherit' }}">{{ $settings['currency'] }} {{ money($supplier->balance) }}</b></div>
</div>

<div class="grid-2" style="gap:16px;align-items:start">
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Purchases</h3></div>
        <table class="table">
            <thead><tr><th>GRN</th><th>Date</th><th>Invoice</th><th>Due</th><th class="num">Total</th><th class="num">Balance</th></tr></thead>
            <tbody>
            @forelse ($purchases as $p)
                <tr><td><a href="{{ route('purchases.show', $p->id) }}">{{ $p->ref_no }}</a></td><td>{{ $p->purchase_date }}</td><td>{{ $p->invoice_no }}</td>
                    <td>{{ $p->due_date ?: '—' }}</td><td class="num">{{ money($p->total) }}</td>
                    <td class="num">@if ($p->total - $p->settled > 0)<span class="badge {{ $p->due_date && $p->due_date < now()->toDateString() ? 'badge-red' : 'badge-amber' }}">{{ money($p->total - $p->settled) }}</span>@else<span class="badge badge-green">Paid</span>@endif</td></tr>
            @empty
                <tr><td colspan="6" class="empty">No purchases.</td></tr>
            @endforelse
            </tbody>
        </table>
        {{ $purchases->links() }}
    </div>
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Payments made</h3></div>
        <table class="table">
            <thead><tr><th>Date</th><th>Method</th><th>Ref</th><th>Note</th><th class="num">Amount</th></tr></thead>
            <tbody>
            @forelse ($payments as $p)
                <tr><td>{{ $p->created_at->format('Y-m-d') }}</td><td>{{ ucfirst($p->method) }}</td><td>{{ $p->ref_no }}</td><td>{{ $p->note }}</td><td class="num">{{ money($p->amount) }}</td></tr>
            @empty
                <tr><td colspan="5" class="empty">No payments.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if ($returns->count())
            <div class="card-pad" style="padding-bottom:0"><h3 style="margin:10px 0">Returns to this supplier</h3></div>
            <table class="table">
                <thead><tr><th>Return</th><th>Date</th><th>Refund</th><th class="num">Total</th></tr></thead>
                <tbody>
                @foreach ($returns as $r)
                    <tr><td><a href="{{ route('purchase-returns.show', $r->id) }}">{{ $r->return_no }}</a></td><td>{{ $r->return_date }}</td><td>{{ $r->refund_method === 'cash' ? 'Cash' : 'Credit' }}</td><td class="num">{{ money($r->total) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
</div>

@include('suppliers._form', ['id' => 'mEditS', 'title' => 'Edit Supplier', 'action' => route('suppliers.update', $supplier), 'verb' => 'PUT', 's' => $supplier])

@include('suppliers._pay', ['id' => 'mPayS', 'action' => route('suppliers.payment', $supplier), 'amount' => $supplier->balance, 'invoices' => $unpaid])
@endsection
