@extends('layouts.app')
@section('title', $po->po_no)

@php [$label, $badge] = \App\Models\PurchaseOrder::STATUS[$po->status] ?? [$po->status, 'badge-gray']; @endphp

@section('content')
<div class="page-head">
    <a href="{{ route('purchase-orders.index') }}" class="btn btn-ghost no-print"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Purchase Order {{ $po->po_no }} <span class="badge {{ $badge }}" style="font-size:13px;vertical-align:middle">{{ $label }}</span></h2>
    <div class="spacer"></div>
    @if (in_array($po->status, ['open', 'partial']))
        <a class="btn btn-success no-print" href="{{ route('purchases.create', ['po' => $po->id]) }}"><i class="fa-solid fa-truck-ramp-box"></i> Receive goods (GRN)</a>
        <form method="post" action="{{ route('purchase-orders.status', $po) }}" class="no-print"
              data-confirm="{{ $po->status === 'open' ? 'Cancel this purchase order?' : 'Close this order? The remaining quantities will not be received.' }}">
            @csrf
            <input type="hidden" name="action" value="{{ $po->status === 'open' ? 'cancel' : 'close' }}">
            <button class="btn btn-danger">{{ $po->status === 'open' ? 'Cancel PO' : 'Close (short)' }}</button>
        </form>
    @endif
    <button class="btn no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<div class="print-only" style="margin-bottom:12px">
    <h2 style="margin:0">{{ $settings['store_name'] }}</h2>
    <div>{{ $settings['store_address'] }} {{ $settings['store_phone'] ? '· '.$settings['store_phone'] : '' }}</div>
    <h3>PURCHASE ORDER {{ $po->po_no }}</h3>
</div>

<div class="card card-pad" style="margin-bottom:16px">
    <div class="grid-3">
        <div><small class="muted">Supplier</small><div><b>{{ $po->supplier->name }}</b><br>{{ $po->supplier->phone }}</div></div>
        <div><small class="muted">PO date</small><div>{{ $po->po_date->format('Y-m-d') }}</div></div>
        <div><small class="muted">Expected delivery</small><div>{{ $po->expected_date?->format('Y-m-d') ?? '—' }}</div></div>
    </div>
</div>

<div class="card" style="margin-bottom:16px">
    <table class="table">
        <thead><tr><th>#</th><th>Code</th><th>Item</th><th class="num">Ordered</th><th class="num">Received</th><th class="num">Balance</th><th class="num">Cost / unit</th><th class="num">Total</th></tr></thead>
        <tbody>
        @foreach ($po->items as $i => $it)
            @php $bal = max(round($it->qty - $it->received_qty, 3), 0); @endphp
            <tr>
                <td>{{ $i + 1 }}</td><td>{{ $it->product->code }}</td><td>{{ $it->product->name }}</td>
                <td class="num">{{ qty($it->qty) }} {{ $it->unit }}</td>
                <td class="num">{{ qty($it->received_qty) }}</td>
                <td class="num">@if ($bal > 0)<span class="badge badge-amber">{{ qty($bal) }}</span>@else<span class="badge badge-green">✓</span>@endif</td>
                <td class="num">{{ money($it->unit_cost) }}</td>
                <td class="num">{{ money($it->line_total) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr><td colspan="7" class="num"><b>Total</b></td><td class="num"><b>{{ money($po->total) }}</b></td></tr></tfoot>
    </table>
</div>

@if ($po->purchases->count())
<div class="card no-print">
    <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">Goods received (GRNs)</h3></div>
    <table class="table">
        <thead><tr><th>GRN</th><th>Date</th><th>Supplier invoice</th><th class="num">Total</th></tr></thead>
        <tbody>
        @foreach ($po->purchases as $g)
            <tr><td><a href="{{ route('purchases.show', $g->id) }}">{{ $g->ref_no }}</a></td><td>{{ $g->purchase_date->format('Y-m-d') }}</td><td>{{ $g->invoice_no ?: '—' }}</td><td class="num">{{ money($g->total) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
@endif
<p class="muted">Prepared by {{ $po->user->name }}@if ($po->note) · {{ $po->note }}@endif</p>
@endsection
