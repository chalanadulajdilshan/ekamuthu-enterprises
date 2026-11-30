@extends('layouts.app')
@section('title', 'Live Stock')

@section('content')
<div class="page-head">
    <h2>Live Stock · {{ $currentBranch->name }}</h2>
    <small class="muted"><i class="fa-solid fa-circle" style="color:var(--green-600);font-size:8px"></i> Updates every 30 s · last <span id="lsUpdated">{{ now()->format('h:i:s A') }}</span></small>
</div>

<div class="card card-pad">
    <form class="filters" method="get" id="lsFilters">
        <input class="input" name="q" value="{{ request('q') }}" placeholder="Item name, code or barcode..." style="min-width:260px" autofocus>
        <select class="input" name="category">
            <option value="">All categories</option>
            @foreach ($categories as $c)<option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>@endforeach
        </select>
        <select class="input" name="brand">
            <option value="">All brands</option>
            @foreach ($brands as $b)<option value="{{ $b->id }}" @selected(request('brand') == $b->id)>{{ $b->name }}</option>@endforeach
        </select>
        <select class="input" name="show">
            <option value="in" @selected($show === 'in')>In stock</option>
            <option value="all" @selected($show === 'all')>All items</option>
            <option value="low" @selected($show === 'low')>Low stock</option>
            <option value="out" @selected($show === 'out')>Out of stock</option>
        </select>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
    </form>

    <div id="lsArea">
        @include('live-stock.table')
    </div>
</div>
@endsection

@push('scripts')
<script>
    // Re-fetch the stock table every 30 s while the tab is visible, keeping filters and page.
    (() => {
        const area = document.getElementById('lsArea');
        const stamp = document.getElementById('lsUpdated');
        const refresh = async () => {
            if (document.hidden) return;
            const url = new URL(window.location.href);
            url.searchParams.set('partial', '1');
            try {
                const res = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) return;
                area.innerHTML = await res.text();
                stamp.textContent = new Date().toLocaleTimeString('en-US');
            } catch (e) { /* offline – try again next tick */ }
        };
        setInterval(refresh, 30000);
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
        // Changing a dropdown applies the filter straight away.
        document.querySelectorAll('#lsFilters select').forEach(s => s.addEventListener('change', () => s.form.submit()));
    })();
</script>
@endpush
