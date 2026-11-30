@extends('layouts.app')
@section('title', 'Stock Valuation')

@section('content')
<div class="page-head">
    <h2>Stock Valuation · {{ $all ? 'All branches' : $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn no-print" href="{{ request()->fullUrlWithQuery(['export' => 'csv', 'page' => null]) }}"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    <button class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<form class="filters no-print" method="get">
    <select class="input" name="branch">
        <option value="">{{ $currentBranch->name }}</option>
        <option value="all" @selected($all)>All branches</option>
    </select>
    <select class="input" name="category">
        <option value="">All categories</option>
        @foreach ($categories as $c)<option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>@endforeach
    </select>
    <select class="input" name="sort">
        <option value="cost_value" @selected($sort === 'cost_value')>Highest value first</option>
        <option value="qty" @selected($sort === 'qty')>Highest qty first</option>
        <option value="name" @selected($sort === 'name')>Name</option>
    </select>
    <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button>
</form>

<p class="muted print-only">As at {{ now()->format('d M Y h:i A') }}</p>

<div class="stats">
    <div class="stat"><small>Items in stock</small><b>{{ number_format($totals->items ?? 0) }}</b></div>
    <div class="stat"><small>Value at cost · {{ $settings['currency'] }}</small><b style="color:var(--blue-600)">{{ money($totals->cost_value ?? 0) }}</b></div>
    <div class="stat"><small>Value at selling price</small><b>{{ money($totals->retail_value ?? 0) }}</b></div>
    <div class="stat"><small>Expected profit</small><b style="color:var(--green-600)">{{ money(($totals->retail_value ?? 0) - ($totals->cost_value ?? 0)) }}</b></div>
</div>

<div class="grid-2" style="gap:16px;align-items:start;grid-template-columns:1fr 2fr">
    <div class="card">
        <div class="card-pad" style="padding-bottom:0"><h3 style="margin:0 0 10px">By category</h3></div>
        <table class="table">
            <thead><tr><th>Category</th><th class="num">Items</th><th class="num">At cost</th><th class="num">At selling</th></tr></thead>
            <tbody>
            @forelse ($byCategory as $c)
                <tr><td><a href="{{ request()->fullUrlWithQuery(['category' => $c->id, 'page' => null]) }}">{{ $c->name }}</a></td><td class="num">{{ $c->items }}</td><td class="num">{{ money($c->cost_value) }}</td><td class="num">{{ money($c->retail_value) }}</td></tr>
            @empty
                <tr><td colspan="4" class="empty">No stock.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card">
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th>Code</th><th>Item</th><th class="num">Qty</th><th class="num">Cost</th><th class="num">Selling</th><th class="num">Value (cost)</th><th class="num">Value (selling)</th></tr></thead>
                <tbody>
                @forelse ($items as $r)
                    <tr>
                        <td><b>{{ $r->code }}</b></td><td>{{ $r->name }}<br><small class="muted">{{ $r->category }}</small></td>
                        <td class="num">{{ qty($r->qty) }} {{ $r->unit }}</td>
                        <td class="num">{{ money($r->cost_price) }}</td><td class="num">{{ money($r->sell_price) }}</td>
                        <td class="num"><b>{{ money($r->cost_value) }}</b></td><td class="num">{{ money($r->retail_value) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="empty">No stock.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="no-print">{{ $items->links() }}</div>
    </div>
</div>
<p class="muted" style="font-size:12.5px">Only items with stock above zero are valued.@if ((float) $settings['cost_from_sell_pct'] > 0) Cost = selling price − {{ qty($settings['cost_from_sell_pct'], 2) }}% (Settings).@endif</p>
@endsection
