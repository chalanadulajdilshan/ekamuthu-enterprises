@extends('layouts.app')
@section('title', 'Sales Returns')

@section('content')
<div class="page-head">
    <h2>Sales Returns · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn btn-primary" href="{{ route('returns.create') }}"><i class="fa-solid fa-rotate-left"></i> New Return</a>
</div>

@component('reports._range', ['range' => $range])
    <div><label class="lbl">Return / bill no</label><input class="input" name="q" value="{{ request('q') }}" placeholder="Search..."></div>
@endcomponent

<div class="stats">
    <div class="stat"><small>Returns</small><b>{{ number_format($totals->n) }}</b></div>
    <div class="stat"><small>Total refunded</small><b style="color:var(--red-600)">{{ money($totals->total) }}</b></div>
    <div class="stat"><small>Cash refunds</small><b>{{ money($totals->cash) }}</b></div>
    <div class="stat"><small>To customer accounts</small><b>{{ money($totals->total - $totals->cash) }}</b></div>
</div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Return No</th><th>Date</th><th>Bill</th><th>Customer</th><th>By</th><th class="num">Items</th><th>Refund</th><th>Reason</th><th class="num">Amount</th><th></th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td><b>{{ $r->return_no }}</b></td>
                    <td>{{ \Carbon\Carbon::parse($r->created_at)->format('Y-m-d h:i A') }}</td>
                    <td>{{ $r->bill_no }}</td>
                    <td>{{ $r->customer ?? 'Walk-in' }}</td>
                    <td class="muted">{{ $r->cashier }}</td>
                    <td class="num">{{ $r->item_count }}</td>
                    <td><span class="badge badge-{{ $r->refund_method === 'cash' ? 'amber' : 'blue' }}">{{ $r->refund_method === 'cash' ? 'Cash' : 'Account' }}</span></td>
                    <td class="muted">{{ $r->reason }}</td>
                    <td class="num"><b>{{ money($r->total) }}</b></td>
                    <td style="text-align:right;white-space:nowrap"><a class="btn btn-sm" href="{{ route('returns.show', $r->id) }}" title="View / print"><i class="fa-solid fa-print"></i></a></td>
                </tr>
            @empty
                <tr><td colspan="10" class="empty">No returns in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection
