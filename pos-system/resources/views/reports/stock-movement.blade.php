@extends('layouts.app')
@section('title', 'Stock Movement')

@section('content')
@php
    $fmt = fn ($d) => \Carbon\Carbon::parse($d)->format('d M Y');
    $typeNames = ['sale' => 'Sale', 'purchase' => 'Purchase', 'stock_in' => 'Stock in', 'adjust' => 'Adjustment', 'void' => 'Void return', 'return' => 'Sales return', 'opening' => 'Opening'];
@endphp
<div class="page-head">
    <h2>Stock Movement · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn no-print" href="{{ request()->fullUrlWithQuery(['export' => 'csv', 'page' => null]) }}"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    <button type="button" class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<p class="muted" style="margin:-6px 0 14px">{{ $fmt($range[0]) }} → {{ $fmt($range[1]) }} · <b>{{ $days }} {{ $days === 1 ? 'day' : 'days' }}</b></p>

<div class="stats">
    <a class="stat" href="{{ request()->fullUrlWithQuery(['show' => 'in', 'page' => null]) }}" style="{{ $show === 'in' ? 'outline:2px solid var(--green-600)' : '' }}">
        <small>Total IN (qty)</small><b style="color:var(--green-600)">{{ qty($totals->in_qty, 3) }}</b></a>
    <a class="stat" href="{{ request()->fullUrlWithQuery(['show' => 'out', 'page' => null]) }}" style="{{ $show === 'out' ? 'outline:2px solid var(--red-600)' : '' }}">
        <small>Total OUT (qty) · cost {{ money($totals->out_cost) }}</small><b style="color:var(--red-600)">{{ qty($totals->out_qty, 3) }}</b></a>
    <a class="stat" href="{{ request()->fullUrlWithQuery(['show' => 'moved', 'page' => null]) }}" style="{{ $show === 'moved' ? 'outline:2px solid var(--blue-600)' : '' }}">
        <small>Items that moved</small><b style="color:var(--blue-600)">{{ number_format($totals->moved ?? 0) }}</b></a>
    <a class="stat" href="{{ request()->fullUrlWithQuery(['show' => 'none', 'page' => null]) }}" style="{{ $show === 'none' ? 'outline:2px solid var(--amber-600)' : '' }}">
        <small>No movement in {{ $days }} days</small><b style="color:var(--amber-600)">{{ number_format($totals->idle ?? 0) }}</b></a>
</div>

<div class="card card-pad">
    <form class="filters no-print" method="get" id="smForm">
        <div><label class="lbl">Last N days</label><input class="input" type="number" min="1" max="3650" id="smDays" value="{{ $range[1] === now()->toDateString() ? $days : '' }}" placeholder="e.g. 30" style="width:100px"></div>
        <div><label class="lbl">From</label><input class="input" type="date" name="from" value="{{ $range[0] }}"></div>
        <div><label class="lbl">To</label><input class="input" type="date" name="to" value="{{ $range[1] }}"></div>
        <div><label class="lbl">Item</label><input class="input" name="q" value="{{ request('q') }}" placeholder="Name, code or barcode..." style="min-width:200px"></div>
        <div><label class="lbl">Category</label><select class="input" name="category">
            <option value="">All categories</option>
            @foreach ($categories as $c)<option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>@endforeach
        </select></div>
        <div><label class="lbl">Brand</label><select class="input" name="brand">
            <option value="">All brands</option>
            @foreach ($brands as $b)<option value="{{ $b->id }}" @selected(request('brand') == $b->id)>{{ $b->name }}</option>@endforeach
        </select></div>
        <div><label class="lbl">Show</label><select class="input" name="show">
            <option value="all" @selected($show === 'all')>All items</option>
            <option value="moved" @selected($show === 'moved')>Moved (in or out)</option>
            <option value="in" @selected($show === 'in')>Came IN</option>
            <option value="out" @selected($show === 'out')>Went OUT</option>
            <option value="none" @selected($show === 'none')>No movement (idle)</option>
        </select></div>
        <div><label class="lbl">Sort</label><select class="input" name="sort">
            <option value="out" @selected($sort === 'out')>Most OUT first</option>
            <option value="in" @selected($sort === 'in')>Most IN first</option>
            <option value="closing" @selected($sort === 'closing')>Lowest closing stock</option>
            <option value="name" @selected($sort === 'name')>Name</option>
        </select></div>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button>
        @foreach ([7, 30, 60, 90] as $n)
            <a class="btn btn-sm btn-ghost" href="{{ request()->fullUrlWithQuery(['from' => now()->subDays($n - 1)->toDateString(), 'to' => now()->toDateString(), 'page' => null]) }}">{{ $n }} days</a>
        @endforeach
        @if (request()->hasAny(['q', 'category', 'brand', 'show', 'sort', 'from', 'to']))<a class="btn btn-ghost" href="{{ route('reports.stock-movement') }}">Reset</a>@endif
    </form>

    <p class="muted print-only" style="margin:0 0 10px">Printed {{ now()->format('d M Y h:i A') }} · {{ $rows->total() }} items</p>

    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th>#</th><th>Code</th><th>Item</th><th>Category</th>
                <th class="num">Opening</th><th class="num">IN</th><th class="num">OUT</th><th class="num">Closing</th>
                <th>Status</th><th>Last movement</th><th class="num">Idle days</th>
                <th class="no-print"></th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $i => $r)
                @php($other = fn ($total, $part) => round((float) $total - (float) $part, 3))
                <tr>
                    <td>{{ $rows->firstItem() + $i }}</td>
                    <td><b>{{ $r->code }}</b></td>
                    <td>{{ $r->name }}</td>
                    <td class="muted">{{ $r->category }}</td>
                    <td class="num">{{ qty($r->opening, 3) }}</td>
                    <td class="num">
                        @if ($r->in_qty > 0)
                            <b style="color:var(--green-600)">+{{ qty($r->in_qty, 3) }}</b>
                            <br><small class="muted">
                                @if ($r->purchase_in > 0)Purchase {{ qty($r->purchase_in, 3) }}@endif
                                @if ($r->return_in > 0) · Return {{ qty($r->return_in, 3) }}@endif
                                @if ($other($r->in_qty, $r->purchase_in + $r->return_in) > 0) · Adj {{ qty($other($r->in_qty, $r->purchase_in + $r->return_in), 3) }}@endif
                            </small>
                        @else <span class="muted">—</span> @endif
                    </td>
                    <td class="num">
                        @if ($r->out_qty > 0)
                            <b style="color:var(--red-600)">−{{ qty($r->out_qty, 3) }}</b>
                            <br><small class="muted">
                                @if ($r->sale_out > 0)Sold {{ qty($r->sale_out, 3) }}@endif
                                @if ($other($r->out_qty, $r->sale_out) > 0) · Adj {{ qty($other($r->out_qty, $r->sale_out), 3) }}@endif
                            </small>
                        @else <span class="muted">—</span> @endif
                    </td>
                    <td class="num"><b>{{ qty($r->closing, 3) }}</b> <small class="muted">{{ $r->unit }}</small></td>
                    <td>
                        @if ($r->closing > 0)<span class="badge badge-green">In stock</span>
                        @else<span class="badge badge-red">Out of stock</span>@endif
                    </td>
                    <td>
                        @if ($r->last_at){{ $r->last_at->format('d M Y') }}<br><small class="muted">{{ $typeNames[$r->last_type] ?? ucfirst($r->last_type) }}</small>
                        @else<span class="muted">Never</span>@endif
                    </td>
                    <td class="num">
                        @if ($r->idle_days === null)<span class="muted">—</span>
                        @else<span class="badge badge-{{ $r->idle_days >= 90 ? 'red' : ($r->idle_days >= 30 ? 'amber' : 'gray') }}">{{ $r->idle_days }}</span>@endif
                    </td>
                    <td class="no-print" style="white-space:nowrap;text-align:right">
                        <a class="btn btn-sm" href="{{ route('inventory.movements', $r->id) }}" title="Stock history"><i class="fa-solid fa-clock-rotate-left"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="12" class="empty">No items match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="no-print">{{ $rows->links() }}</div>
    <p class="muted no-print" style="font-size:12px;margin:10px 0 0">
        IN = purchases, scanned stock-in, opening stock, voided bills, sales returns and + adjustments. OUT = sales and − adjustments.
        Opening / closing are the stock at the start / end of the period. Idle days = days from the last movement to the end of the period.
    </p>
</div>

<script>
    // "Last N days" fills From / To (ending today).
    document.getElementById('smDays').addEventListener('input', function () {
        const n = parseInt(this.value, 10);
        if (!n || n < 1) return;
        const iso = d => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
        const to = new Date(), from = new Date();
        from.setDate(to.getDate() - (n - 1));
        const f = document.getElementById('smForm');
        f.elements.from.value = iso(from);
        f.elements.to.value = iso(to);
    });
</script>
@endsection
