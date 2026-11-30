@extends('layouts.app')
@section('title', 'Purchase Returns')

@section('content')
<div class="page-head">
    <h2>Purchase Returns · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn btn-primary" href="{{ route('purchase-returns.create') }}"><i class="fa-solid fa-plus"></i> New Purchase Return</a>
</div>

@component('reports._range', ['range' => $range])
    <select class="input" name="supplier">
        <option value="">All suppliers</option>
        @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(request('supplier') == $s->id)>{{ $s->name }}</option>@endforeach
    </select>
@endcomponent

<div class="stats"><div class="stat"><small>Returned value · {{ $settings['currency'] }}</small><b>{{ money($total) }}</b></div></div>

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Return no</th><th>Date</th><th>Supplier</th><th>GRN</th><th>Refund</th><th>Reason</th><th class="num">Total</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td><a href="{{ route('purchase-returns.show', $r->id) }}"><b>{{ $r->return_no }}</b></a></td>
                    <td>{{ $r->return_date }}</td><td>{{ $r->supplier }}</td><td>{{ $r->grn ?: '—' }}</td>
                    <td><span class="badge {{ $r->refund_method === 'cash' ? 'badge-green' : 'badge-blue' }}">{{ $r->refund_method === 'cash' ? 'Cash' : 'Credit' }}</span></td>
                    <td class="muted">{{ $r->reason }}</td>
                    <td class="num">{{ money($r->total) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">No purchase returns in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection
