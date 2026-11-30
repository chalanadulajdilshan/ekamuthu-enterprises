@extends('layouts.app')
@section('title', $ret->return_no)

@section('content')
<div class="page-head">
    <a href="{{ route('purchase-returns.index') }}" class="btn btn-ghost no-print"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>Purchase Return {{ $ret->return_no }}</h2>
    <div class="spacer"></div>
    <button class="btn no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<div class="print-only" style="margin-bottom:12px">
    <h2 style="margin:0">{{ $settings['store_name'] }}</h2>
    <div>{{ $settings['store_address'] }}</div>
    <h3>GOODS RETURN NOTE {{ $ret->return_no }}</h3>
</div>

<div class="card card-pad" style="margin-bottom:16px">
    <div class="grid-3">
        <div><small class="muted">Supplier</small><div><b>{{ $ret->supplier->name }}</b> {{ $ret->supplier->phone }}</div></div>
        <div><small class="muted">Date</small><div>{{ $ret->return_date->format('Y-m-d') }}</div></div>
        <div><small class="muted">Against GRN</small><div>@if ($ret->purchase)<a href="{{ route('purchases.show', $ret->purchase->id) }}">{{ $ret->purchase->ref_no }}</a> {{ $ret->purchase->invoice_no ? '(inv '.$ret->purchase->invoice_no.')' : '' }}@else — @endif</div></div>
    </div>
    <div style="margin-top:10px"><small class="muted">Refund</small> <b>{{ $ret->refund_method === 'cash' ? 'Cash received from supplier' : 'Credit – taken off what we owe' }}</b>@if ($ret->reason) · {{ $ret->reason }}@endif</div>
</div>

<div class="card">
    <table class="table">
        <thead><tr><th>#</th><th>Code</th><th>Item</th><th class="num">Qty</th><th class="num">Cost / unit</th><th class="num">Total</th></tr></thead>
        <tbody>
        @foreach ($ret->items as $i => $it)
            <tr>
                <td>{{ $i + 1 }}</td><td>{{ $it->product->code }}</td><td>{{ $it->product->name }}</td>
                <td class="num">{{ qty($it->qty) }} {{ $it->unit }}</td>
                <td class="num">{{ money($it->unit_cost) }}</td><td class="num">{{ money($it->line_total) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr><td colspan="5" class="num"><b>Total</b></td><td class="num"><b>{{ money($ret->total) }}</b></td></tr></tfoot>
    </table>
</div>
<p class="muted">Entered by {{ $ret->user->name }} · {{ $ret->created_at->format('Y-m-d h:i A') }}</p>
@endsection
