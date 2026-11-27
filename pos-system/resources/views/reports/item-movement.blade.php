@extends('layouts.app')
@section('title', 'Fast / Slow Moving Items')

@section('content')
@php
    $fmt = fn ($d) => \Carbon\Carbon::parse($d)->format('d M Y');
    $classes = ['fast' => ['Fast', 'green'], 'normal' => ['Normal', 'blue'], 'slow' => ['Slow', 'amber'], 'none' => ['No sale', 'red']];
    // Column header that sorts by $key; clicking the active column flips the direction.
    $th = function (string $key, string $label, bool $num = true) use ($sort, $dir) {
        $active = $sort === $key;
        $next = $active ? ($dir === 'asc' ? 'desc' : 'asc') : ($key === 'name' ? 'asc' : 'desc');
        $icon = $active ? ($dir === 'asc' ? 'fa-arrow-up-short-wide' : 'fa-arrow-down-wide-short') : 'fa-sort';
        $url = request()->fullUrlWithQuery(['sort' => $key, 'dir' => $next, 'page' => null]);

        return '<th class="'.($num ? 'num ' : '').'sortable"><a href="'.e($url).'" style="color:inherit;text-decoration:none;white-space:nowrap">'
            .e($label).' <i class="fa-solid '.$icon.'" style="font-size:11px;opacity:'.($active ? 1 : .35).'"></i></a></th>';
    };
    $card = fn (string $key) => request()->fullUrlWithQuery(['show' => $show === $key ? null : $key, 'sort' => null, 'dir' => null, 'page' => null]);
@endphp
<div class="page-head">
    <h2>Fast / Slow Moving Items · {{ $currentBranch->name }}</h2>
    <div class="spacer"></div>
    <a class="btn no-print" href="{{ request()->fullUrlWithQuery(['export' => 'csv', 'page' => null]) }}"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
    <button type="button" class="btn btn-primary no-print" onclick="window.print()"><i class="fa-solid fa-print"></i> Print</button>
</div>

<p class="muted" style="margin:-6px 0 14px">Sales {{ $fmt($range[0]) }} → {{ $fmt($range[1]) }} · <b>{{ $days }} {{ $days === 1 ? 'day' : 'days' }}</b> · stock as of now</p>

<div class="stats">
    <a class="stat" href="{{ $card('fast') }}" style="{{ $show === 'fast' ? 'outline:2px solid var(--green-600)' : '' }}">
        <small>Fast moving (top 20%)</small><b style="color:var(--green-600)">{{ number_format($totals->fast ?? 0) }}</b></a>
    <a class="stat" href="{{ $card('normal') }}" style="{{ $show === 'normal' ? 'outline:2px solid var(--blue-600)' : '' }}">
        <small>Normal</small><b style="color:var(--blue-600)">{{ number_format($totals->normal ?? 0) }}</b></a>
    <a class="stat" href="{{ $card('slow') }}" style="{{ $show === 'slow' ? 'outline:2px solid var(--amber-600)' : '' }}">
        <small>Slow moving (bottom 30%)</small><b style="color:var(--amber-600)">{{ number_format($totals->slow ?? 0) }}</b></a>
    <a class="stat" href="{{ $card('dead') }}" style="{{ $show === 'dead' ? 'outline:2px solid var(--red-600)' : '' }}">
        <small>No sale but in stock · value {{ money($totals->dead_value) }}</small><b style="color:var(--red-600)">{{ number_format($totals->dead ?? 0) }}</b></a>
</div>

<div class="card card-pad">
    <form class="filters no-print" method="get" id="imForm">
        <input type="hidden" name="dir" value="{{ $dir }}">
        <div><label class="lbl">Last N days</label><input class="input" type="number" min="1" max="3650" id="imDays" value="{{ $range[1] === now()->toDateString() ? $days : '' }}" placeholder="e.g. 90" style="width:100px"></div>
        <div><label class="lbl">From</label><input class="input" type="date" name="from" value="{{ $range[0] }}"></div>
        <div><label class="lbl">To</label><input class="input" type="date" name="to" value="{{ $range[1] }}"></div>
        <div><label class="lbl">Item</label><input class="input" name="q" value="{{ request('q') }}" placeholder="Name, code or barcode..." style="min-width:180px"></div>
        <div><label class="lbl">Category</label><select class="input" name="category">
            <option value="">All categories</option>
            @foreach ($categories as $c)<option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>@endforeach
        </select></div>
        <div><label class="lbl">Brand</label><select class="input" name="brand">
            <option value="">All brands</option>
            @foreach ($brands as $b)<option value="{{ $b->id }}" @selected(request('brand') == $b->id)>{{ $b->name }}</option>@endforeach
        </select></div>
        <div><label class="lbl">Stock from – to</label>
            <span style="display:flex;gap:4px">
                <input class="input" type="number" step="any" name="stock_min" value="{{ request('stock_min') }}" placeholder="min" style="width:75px">
                <input class="input" type="number" step="any" name="stock_max" value="{{ request('stock_max') }}" placeholder="max" style="width:75px">
            </span></div>
        <div><label class="lbl">Show</label><select class="input" name="show">
            <option value="all" @selected($show === 'all')>All items</option>
            <option value="fast" @selected($show === 'fast')>Fast moving</option>
            <option value="normal" @selected($show === 'normal')>Normal</option>
            <option value="slow" @selected($show === 'slow')>Slow moving</option>
            <option value="dead" @selected($show === 'dead')>No sale, in stock (dead stock)</option>
            <option value="none" @selected($show === 'none')>No sale (any stock)</option>
        </select></div>
        <div><label class="lbl">Sort</label><select class="input" name="sort" id="imSort">
            <option value="sold" data-dir="desc" @selected($sort === 'sold' && $dir === 'desc')>Most sold first</option>
            <option value="sold" data-dir="asc" @selected($sort === 'sold' && $dir === 'asc')>Least sold first</option>
            <option value="stock" data-dir="desc" @selected($sort === 'stock' && $dir === 'desc')>Stock: high → low</option>
            <option value="stock" data-dir="asc" @selected($sort === 'stock' && $dir === 'asc')>Stock: low → high</option>
            <option value="value" data-dir="desc" @selected($sort === 'value' && $dir === 'desc')>Stock value: high → low</option>
            <option value="cover" data-dir="desc" @selected($sort === 'cover' && $dir === 'desc')>Most over-stocked (cover)</option>
            <option value="last" data-dir="asc" @selected($sort === 'last' && $dir === 'asc')>Not sold for longest</option>
            <option value="name" data-dir="asc" @selected($sort === 'name')>Name</option>
        </select></div>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Apply</button>
        @foreach ([30, 90, 180, 365] as $n)
            <a class="btn btn-sm btn-ghost" href="{{ request()->fullUrlWithQuery(['from' => now()->subDays($n - 1)->toDateString(), 'to' => now()->toDateString(), 'page' => null]) }}">{{ $n }} days</a>
        @endforeach
        @if (request()->hasAny(['q', 'category', 'brand', 'show', 'sort', 'from', 'to', 'stock_min', 'stock_max']))<a class="btn btn-ghost" href="{{ route('reports.item-movement') }}">Reset</a>@endif
    </form>

    <p class="muted print-only" style="margin:0 0 10px">Printed {{ now()->format('d M Y h:i A') }} · {{ $rows->total() }} items</p>

    <div class="table-wrap">
        <table class="table">
            <thead><tr>
                <th>#</th><th>Code</th>{!! $th('name', 'Item', false) !!}<th>Category</th>
                {!! $th('stock', 'Stock now') !!}{!! $th('sold', 'Sold') !!}<th class="num">Bills</th><th class="num">Sales value</th>
                <th class="num">Avg / month</th>{!! $th('cover', 'Stock cover') !!}{!! $th('value', 'Stock value') !!}
                {!! $th('last', 'Last sold', false) !!}<th>Last received</th><th>Class</th>
                <th class="no-print"></th>
            </tr></thead>
            <tbody>
            @forelse ($rows as $i => $r)
                @php([$cls, $color] = $classes[$r->class])
                <tr>
                    <td>{{ $rows->firstItem() + $i }}</td>
                    <td><b>{{ $r->code }}</b></td>
                    <td>{{ $r->name }}</td>
                    <td class="muted">{{ $r->category }}</td>
                    <td class="num"><b style="{{ $r->stock <= 0 ? 'color:var(--red-600)' : '' }}">{{ qty($r->stock, 3) }}</b> <small class="muted">{{ $r->unit }}</small></td>
                    <td class="num">
                        @if ($r->sold > 0)<b>{{ qty($r->sold, 3) }}</b>@else<span class="muted">0</span>@endif
                        @if ($r->returned > 0)<br><small class="muted">{{ qty($r->returned, 3) }} returned</small>@endif
                    </td>
                    <td class="num">{{ $r->bills ?: '' }}</td>
                    <td class="num">{{ $r->sales_value > 0 ? money($r->sales_value) : '' }}</td>
                    <td class="num">{{ $r->sold > 0 ? qty($r->sold / $days * 30, 1) : '' }}</td>
                    <td class="num">
                        @if ($r->cover === null)
                            @if ($r->stock > 0)<span class="badge badge-red">No sale</span>@else<span class="muted">—</span>@endif
                        @else
                            @php($cv = (int) round($r->cover))
                            <span class="badge badge-{{ $cv > 365 ? 'red' : ($cv > 90 ? 'amber' : 'gray') }}">{{ $cv > 730 ? round($cv / 365, 1).' yrs' : $cv.' days' }}</span>
                        @endif
                    </td>
                    <td class="num">{{ $r->stock_value > 0 ? money($r->stock_value) : '' }}</td>
                    <td>
                        @if ($r->last_sold){{ $r->last_sold->format('d M Y') }}<br><small class="muted">{{ $r->sold_ago }} days ago</small>
                        @else<span class="muted">Never</span>@endif
                    </td>
                    <td>
                        @if ($r->last_in){{ $r->last_in->format('d M Y') }}<br><small class="muted">{{ $r->in_ago }} days ago</small>
                        @else<span class="muted">—</span>@endif
                    </td>
                    <td><span class="badge badge-{{ $color }}">{{ $cls }}</span></td>
                    <td class="no-print" style="white-space:nowrap;text-align:right">
                        <a class="btn btn-sm" href="{{ route('inventory.movements', $r->id) }}" title="Stock history"><i class="fa-solid fa-clock-rotate-left"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="15" class="empty">No items match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="no-print">{{ $rows->links() }}</div>
    <p class="muted no-print" style="font-size:12px;margin:10px 0 0">
        Sold = qty sold in the period minus sales returns. Class compares items that sold in the period:
        <b>Fast</b> = top 20% @if ($fastMin < 1e14)(sold {{ qty($fastMin, 3) }} or more)@endif, <b>Slow</b> = bottom 30% (sold {{ qty(max($slowMax, 0), 3) }} or less), <b>No sale</b> = nothing sold.
        Stock cover = how many days the current stock lasts at this period's selling rate.
        Stock value is at cost price. Total stock value: <b>{{ money($totals->stock_value) }}</b>. Click a column heading to sort; click again to reverse.
    </p>
</div>

<script>
    (function () {
        const f = document.getElementById('imForm');
        // "Last N days" fills From / To (ending today).
        document.getElementById('imDays').addEventListener('input', function () {
            const n = parseInt(this.value, 10);
            if (!n || n < 1) return;
            const iso = d => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            const to = new Date(), from = new Date();
            from.setDate(to.getDate() - (n - 1));
            f.elements.from.value = iso(from);
            f.elements.to.value = iso(to);
        });
        // Each sort option carries its own direction.
        f.addEventListener('submit', () => {
            const o = document.getElementById('imSort').selectedOptions[0];
            f.elements.dir.value = o.dataset.dir;
        });
    })();
</script>
@endsection
