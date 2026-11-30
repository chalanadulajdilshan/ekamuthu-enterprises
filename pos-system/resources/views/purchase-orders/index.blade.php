@extends('layouts.app')
@section('title', 'Purchase Orders')

@php $statuses = \App\Models\PurchaseOrder::STATUS; @endphp

@section('content')
<div class="page-head">
    <h2>Purchase Orders · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn btn-primary" href="{{ route('purchase-orders.create') }}"><i class="fa-solid fa-plus"></i> New Purchase Order</a>
</div>

<div class="card card-pad">
    <form class="filters" method="get">
        <input class="input" name="q" value="{{ request('q') }}" placeholder="PO no...">
        <select class="input" name="supplier">
            <option value="">All suppliers</option>
            @foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(request('supplier') == $s->id)>{{ $s->name }}</option>@endforeach
        </select>
        <select class="input" name="status">
            <option value="" @selected(request()->has('status') && request('status') === null)>All</option>
            @foreach ($statuses as $k => [$label])<option value="{{ $k }}" @selected(request('status') === $k)>{{ $label }}</option>@endforeach
        </select>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
        @unless (request()->has('status'))<span class="muted" style="align-self:center">Showing open / partly received orders</span>@endunless
    </form>
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>PO no</th><th>Date</th><th>Supplier</th><th>Expected</th><th>Status</th><th class="num">Total</th><th></th></tr></thead>
            <tbody>
            @forelse ($orders as $o)
                @php [$label, $badge] = $statuses[$o->status] ?? [$o->status, 'badge-gray']; @endphp
                <tr>
                    <td><a href="{{ route('purchase-orders.show', $o->id) }}"><b>{{ $o->po_no }}</b></a></td>
                    <td>{{ $o->po_date }}</td>
                    <td>{{ $o->supplier }}</td>
                    <td>{{ $o->expected_date ?: '—' }}@if ($o->expected_date && $o->expected_date < now()->toDateString() && in_array($o->status, ['open', 'partial'])) <span class="badge badge-red">Late</span>@endif</td>
                    <td><span class="badge {{ $badge }}">{{ $label }}</span></td>
                    <td class="num">{{ money($o->total) }}</td>
                    <td style="text-align:right">
                        @if (in_array($o->status, ['open', 'partial']))
                            <a class="btn btn-sm btn-success" href="{{ route('purchases.create', ['po' => $o->id]) }}"><i class="fa-solid fa-truck-ramp-box"></i> Receive (GRN)</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty">No purchase orders.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $orders->links() }}
</div>
@endsection
