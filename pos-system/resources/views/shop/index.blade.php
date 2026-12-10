@extends('shop.layout')

@section('title', $current->name ?? ($f->term !== '' ? 'Search: '.$f->term : 'All products'))

@section('content')
@php
    $params = request()->only('q', 'category', 'sub', 'brand', 'sort', 'stock', 'min', 'max');
    // URL of this page with some filters changed (null removes one); always back to page 1.
    $keep = fn (array $over = []) => route('shop', array_filter(array_merge($params, $over), fn ($v) => $v !== null && $v !== ''));
    $cur = $settings['currency'] ?: 'LKR';
    $chips = [];
    if ($f->term !== '') $chips[] = ['Search: “'.$f->term.'”', $keep(['q' => null])];
    if ($current) $chips[] = [$current->name, $keep(['category' => null, 'sub' => null])];
    if ($f->subId && ($s = $subs->firstWhere('id', $f->subId))) $chips[] = [$s->name, $keep(['sub' => null])];
    if ($currentBrand) $chips[] = ['Brand: '.$currentBrand->name, $keep(['brand' => null])];
    if ($f->min !== null || $f->max !== null) $chips[] = ['Price: '.($f->min !== null ? money($f->min) : '0').' – '.($f->max ? money($f->max) : 'any'), $keep(['min' => null, 'max' => null])];
    if ($f->inStockOnly) $chips[] = ['In stock only', $keep(['stock' => null])];
@endphp

<div class="shop">
    <details class="side" id="filters">
        <summary class="side-toggle"><i class="fa-solid fa-sliders"></i> Filters @if (count($chips))<span class="count">{{ count($chips) }}</span>@endif</summary>
        <div class="side-body">
            <section class="side-box">
                <h3>Categories</h3>
                <ul class="side-list">
                    <li><a href="{{ $keep(['category' => null, 'sub' => null]) }}" class="{{ ! $current ? 'on' : '' }}">All products</a></li>
                    @foreach ($categories as $c)
                        <li>
                            <a href="{{ $keep(['category' => $c->id, 'sub' => null]) }}" class="{{ $current && $current->id == $c->id ? 'on' : '' }}">
                                <span>{{ $c->name }}</span><small>{{ number_format($c->count) }}</small>
                            </a>
                            @if ($current && $current->id == $c->id && $subs->isNotEmpty())
                                <ul class="side-sub">
                                    @foreach ($subs as $s)
                                        <li><a href="{{ $keep(['sub' => $s->id]) }}" class="{{ $f->subId == $s->id ? 'on' : '' }}"><span>{{ $s->name }}</span><small>{{ number_format($s->count) }}</small></a></li>
                                    @endforeach
                                </ul>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>

            @if ($brands->isNotEmpty())
                <section class="side-box">
                    <h3>Brands</h3>
                    @if ($brands->count() > 10)
                        <input type="search" class="side-find" placeholder="Find a brand…" aria-label="Find a brand" data-find="#brandList">
                    @endif
                    <ul class="side-list side-scroll" id="brandList">
                        <li><a href="{{ $keep(['brand' => null]) }}" class="{{ ! $f->brandId ? 'on' : '' }}">All brands</a></li>
                        @foreach ($brands as $b)
                            <li data-name="{{ mb_strtolower($b->name) }}"><a href="{{ $keep(['brand' => $b->id]) }}" class="{{ $f->brandId == $b->id ? 'on' : '' }}"><span>{{ $b->name }}</span><small>{{ number_format($b->count) }}</small></a></li>
                        @endforeach
                    </ul>
                </section>
            @endif

            <section class="side-box">
                <h3>Price ({{ $cur }})</h3>
                <form method="get" action="{{ route('shop') }}" class="price-form">
                    @foreach (array_diff_key($params, ['min' => 1, 'max' => 1]) as $k => $v)
                        @if ($v !== null && $v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                    @endforeach
                    <input type="number" name="min" min="0" step="1" value="{{ $f->min !== null ? (int) $f->min : '' }}" placeholder="Min" aria-label="Minimum price">
                    <span>–</span>
                    <input type="number" name="max" min="0" step="1" value="{{ $f->max ? (int) $f->max : '' }}" placeholder="Max" aria-label="Maximum price">
                    <button type="submit" aria-label="Apply price"><i class="fa-solid fa-chevron-right"></i></button>
                </form>
            </section>

            <section class="side-box">
                <h3>Availability</h3>
                <a class="toggle {{ $f->inStockOnly ? 'on' : '' }}" href="{{ $keep(['stock' => $f->inStockOnly ? null : 1]) }}">
                    <span class="sw" aria-hidden="true"></span> In stock only
                </a>
            </section>
        </div>
    </details>

    <section class="results">
        <div class="head">
            <div>
                <h1>{{ $current->name ?? 'All products' }}</h1>
                <p class="muted">{{ number_format($items->total()) }} {{ $items->total() === 1 ? 'item' : 'items' }}</p>
            </div>
            <form method="get" action="{{ route('shop') }}" class="sort">
                @foreach (array_diff_key($params, ['sort' => 1]) as $k => $v)
                    @if ($v !== null && $v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
                @endforeach
                <label for="sort" class="muted">Sort by</label>
                <select id="sort" name="sort" onchange="this.form.submit()">
                    <option value="featured" @selected($f->sort === 'featured')>Featured</option>
                    <option value="name" @selected($f->sort === 'name')>Name A–Z</option>
                    <option value="price_asc" @selected($f->sort === 'price_asc')>Price: low to high</option>
                    <option value="price_desc" @selected($f->sort === 'price_desc')>Price: high to low</option>
                    <option value="new" @selected($f->sort === 'new')>Newest</option>
                </select>
                <noscript><button type="submit">Go</button></noscript>
            </form>
        </div>

        @if (count($chips))
            <div class="chips">
                @foreach ($chips as [$label, $url])
                    <a href="{{ $url }}" class="chip-x">{{ $label }} <i class="fa-solid fa-xmark" aria-label="Remove"></i></a>
                @endforeach
                <a href="{{ route('shop') }}" class="clear">Clear all</a>
            </div>
        @endif

        @if ($items->isEmpty())
            <div class="empty">
                <i class="fa-solid fa-magnifying-glass"></i>
                <h2>No products found</h2>
                <p class="muted">Try removing a filter, or <a href="{{ route('shop') }}">see all products</a>.</p>
            </div>
        @else
            <div class="grid">
                @foreach ($items as $p)
                    @include('shop._card', ['p' => $p])
                @endforeach
            </div>
            @include('shop._pager', ['paginator' => $items])
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
    // Filters are always open on wide screens; on phones they fold behind the "Filters" button.
    (function () {
        var d = document.getElementById('filters');
        var wide = window.matchMedia('(min-width: 900px)');
        var sync = function () { if (wide.matches) d.open = true; };
        sync(); wide.addEventListener('change', sync);
        document.querySelectorAll('[data-find]').forEach(function (input) {
            var list = document.querySelector(input.dataset.find);
            input.addEventListener('input', function () {
                var t = input.value.trim().toLowerCase();
                list.querySelectorAll('li[data-name]').forEach(function (li) {
                    li.hidden = t !== '' && li.dataset.name.indexOf(t) === -1;
                });
            });
        });
    })();
</script>
@endpush
