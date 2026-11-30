@extends('layouts.app')
@section('title', 'Purchase Price History')

@section('content')
<div class="page-head"><h2>Purchase Price History</h2></div>

<form class="filters" method="get" id="phForm">
    <input type="hidden" name="product" id="phPid" value="{{ $product->id ?? '' }}">
    <div style="position:relative;min-width:320px">
        <label class="lbl">Item</label>
        <input class="input" id="phSearch" placeholder="{{ $product ? $product->code.' · '.$product->name : 'Search item (blank = all items)' }}" autocomplete="off" style="width:100%">
    </div>
    <div><label class="lbl">Supplier</label>
        <select class="input" name="supplier"><option value="">All suppliers</option>@foreach ($suppliers as $s)<option value="{{ $s->id }}" @selected(request('supplier') == $s->id)>{{ $s->name }}</option>@endforeach</select></div>
    <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button>
    @if ($product)<a class="btn btn-ghost" href="{{ route('reports.price-history') }}">All items</a>@endif
</form>

@if ($product && $stats && $stats->n)
    <div class="stats">
        <div class="stat"><small>{{ $product->name }}</small><b style="font-size:16px">{{ $stats->n }} purchase(s)</b></div>
        <div class="stat"><small>Lowest cost / {{ $product->unit }}</small><b style="color:var(--green-600)">{{ money($stats->min_cost) }}</b></div>
        <div class="stat"><small>Highest cost / {{ $product->unit }}</small><b style="color:var(--red-600)">{{ money($stats->max_cost) }}</b></div>
        <div class="stat"><small>Average (weighted)</small><b>{{ money($stats->avg_cost) }}</b></div>
        <div class="stat"><small>Selling price now</small><b>{{ money($product->sell_price) }}</b></div>
    </div>
@endif

<div class="card">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Date</th>@unless ($product)<th>Item</th>@endunless<th>Supplier</th><th>GRN / invoice</th><th class="num">Qty</th><th class="num">Cost / unit bought</th><th class="num">Cost / base unit</th><th class="num">Change</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td>{{ $r->purchase_date }}</td>
                    @unless ($product)<td><a href="?product={{ $r->product_id }}"><b>{{ $r->code }}</b> {{ $r->name }}</a></td>@endunless
                    <td><a href="{{ route('suppliers.show', $r->supplier_id) }}">{{ $r->supplier }}</a></td>
                    <td><a href="{{ route('purchases.show', $r->purchase_id) }}">{{ $r->ref_no }}</a>{{ $r->invoice_no ? ' · '.$r->invoice_no : '' }}</td>
                    <td class="num">{{ qty($r->qty) }} {{ $r->unit ?: $r->base_unit }}</td>
                    <td class="num">{{ money($r->unit_cost) }}</td>
                    <td class="num"><b>{{ money($r->base_cost) }}</b> <small class="muted">/ {{ $r->base_unit }}</small></td>
                    <td class="num">@if ($r->change !== null && $r->change != 0)<span class="badge {{ $r->change > 0 ? 'badge-red' : 'badge-green' }}">{{ $r->change > 0 ? '▲' : '▼' }} {{ abs($r->change) }}%</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty">No purchases found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection

@push('scripts')
<script>
    productPicker(document.getElementById('phSearch'), @json(route('products.search')), (p) => {
        document.getElementById('phPid').value = p.id;
        document.getElementById('phForm').submit();
    });
</script>
@endpush
