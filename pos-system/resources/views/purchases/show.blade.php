@extends('layouts.app')
@section('title', $purchase->ref_no)

@section('content')
<div class="page-head">
    <a href="{{ route('purchases.index') }}" class="btn btn-ghost no-print"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>{{ $purchase->ref_no }}</h2>
    <div class="spacer"></div>
    <a class="btn no-print" href="{{ route('purchase-returns.create', ['purchase' => $purchase->id]) }}"><i class="fa-solid fa-rotate-left"></i> Return to supplier</a>
    <a class="btn no-print" href="{{ route('purchases.labels', $purchase) }}"><i class="fa-solid fa-barcode"></i> Print Barcodes</a>
    <button class="btn no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<div class="card card-pad" style="margin-bottom:16px">
    <div class="grid-3">
        <div><small class="muted">Supplier</small><div><b>{{ $purchase->supplier->name }}</b></div></div>
        <div><small class="muted">Date</small><div>{{ $purchase->purchase_date->format('Y-m-d') }}</div></div>
        <div><small class="muted">Supplier invoice</small><div>{{ $purchase->invoice_no ?: '—' }}</div></div>
    </div>
    <div class="grid-3" style="margin-top:12px">
        <div><small class="muted">Due date</small><div>{{ $purchase->due_date?->format('Y-m-d') ?? '—' }}@if ($purchase->due_date && $purchase->due() > 0 && $purchase->due_date->isPast()) <span class="badge badge-red">Overdue</span>@endif</div></div>
        <div><small class="muted">Purchase order</small><div>@if ($purchase->order)<a href="{{ route('purchase-orders.show', $purchase->order->id) }}">{{ $purchase->order->po_no }}</a>@else — @endif</div></div>
        <div><small class="muted">Paid at GRN</small><div>{{ money($purchase->paid) }} ({{ ucfirst($purchase->payment_method) }})</div></div>
    </div>
</div>

<div class="card">
    <table class="table">
        <thead><tr><th>#</th><th>Code</th><th>Product</th><th class="num">Qty</th><th class="num">Cost / unit</th><th class="num">Total</th></tr></thead>
        <tbody>
        @foreach ($purchase->items as $i => $it)
            <tr>
                <td>{{ $i + 1 }}</td><td>{{ $it->product->code }}</td><td>{{ $it->product->name }}</td>
                <td class="num">{{ qty($it->qty) }} {{ $it->unit ?: $it->product->unit }}@if ($it->unit_factor != 1)<br><small class="muted">= {{ qty($it->qty * $it->unit_factor) }} {{ $it->product->unit }}</small>@endif</td>
                <td class="num">{{ round($it->unit_cost, 2) == $it->unit_cost ? money($it->unit_cost) : rtrim(number_format($it->unit_cost, 4), '0') }}</td>
                <td class="num">{{ money($it->line_total) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
            <tr><td colspan="5" class="num">Subtotal</td><td class="num">{{ money($purchase->subtotal) }}</td></tr>
            <tr><td colspan="5" class="num">Discount</td><td class="num">-{{ money($purchase->discount) }}</td></tr>
            <tr><td colspan="5" class="num"><b>Total</b></td><td class="num"><b>{{ money($purchase->total) }}</b></td></tr>
            <tr><td colspan="5" class="num">Paid / settled (incl. later payments & return credits)</td><td class="num">{{ money($purchase->settled) }}</td></tr>
            <tr><td colspan="5" class="num"><b>Still owed on this invoice</b></td><td class="num"><b>{{ money($purchase->due()) }}</b></td></tr>
        </tfoot>
    </table>
</div>
@if ($purchase->returns->count())
<div class="card" style="margin:16px 0">
    <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Returned to supplier</h3></div>
    <table class="table">
        <thead><tr><th>Return</th><th>Date</th><th>Refund</th><th class="num">Total</th></tr></thead>
        <tbody>
        @foreach ($purchase->returns as $r)
            <tr><td><a href="{{ route('purchase-returns.show', $r->id) }}">{{ $r->return_no }}</a></td><td>{{ $r->return_date->format('Y-m-d') }}</td><td>{{ $r->refund_method === 'cash' ? 'Cash' : 'Credit' }}</td><td class="num">{{ money($r->total) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
<p class="muted">Entered by {{ $purchase->user->name }} · {{ $purchase->created_at->format('Y-m-d h:i A') }}@if ($purchase->note) · {{ $purchase->note }}@endif</p>
@endsection
