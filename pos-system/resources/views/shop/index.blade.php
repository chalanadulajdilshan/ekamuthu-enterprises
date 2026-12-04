@extends('shop.layout')

@section('title', $current->name ?? ($filters['term'] !== '' ? 'Search: '.$filters['term'] : 'All products'))

@section('content')
@php
    $keep = fn (array $over = []) => route('shop', array_filter(array_merge(request()->only('q', 'category', 'sub', 'brand', 'sort', 'stock'), $over), fn ($v) => $v !== null && $v !== ''));
@endphp

<div class="head">
    <div>
        <h1>{{ $current->name ?? 'All products' }}</h1>
        <p class="muted">
            {{ number_format($items->total()) }} {{ $items->total() === 1 ? 'item' : 'items' }}
            @if ($filters['term'] !== '') for “{{ $filters['term'] }}” · <a href="{{ $keep(['q' => null, 'page' => null]) }}">clear search</a>@endif
        </p>
    </div>

    <form class="filters" method="get" action="{{ route('shop') }}">
        @foreach (['q' => $filters['term'], 'category' => $filters['categoryId'], 'sub' => $filters['subId']] as $k => $v)
            @if ($v !== null && $v !== '')<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
        @endforeach
        @if ($brands->isNotEmpty())
            <select name="brand" onchange="this.form.submit()" aria-label="Brand">
                <option value="">All brands</option>
                @foreach ($brands as $b)
                    <option value="{{ $b->id }}" @selected($filters['brandId'] == $b->id)>{{ $b->name }}</option>
                @endforeach
            </select>
        @endif
        <select name="sort" onchange="this.form.submit()" aria-label="Sort">
            <option value="name" @selected($filters['sort'] === 'name')>Name A–Z</option>
            <option value="price_asc" @selected($filters['sort'] === 'price_asc')>Price: low to high</option>
            <option value="price_desc" @selected($filters['sort'] === 'price_desc')>Price: high to low</option>
            <option value="new" @selected($filters['sort'] === 'new')>Newest</option>
        </select>
        <label class="check"><input type="checkbox" name="stock" value="1" @checked($filters['inStockOnly']) onchange="this.form.submit()"> In stock only</label>
        <noscript><button type="submit">Apply</button></noscript>
    </form>
</div>

@if ($subs->isNotEmpty())
    <div class="chips">
        <a href="{{ $keep(['sub' => null, 'page' => null]) }}" class="{{ ! $filters['subId'] ? 'on' : '' }}">All {{ $current->name ?? '' }}</a>
        @foreach ($subs as $s)
            <a href="{{ $keep(['sub' => $s->id, 'page' => null]) }}" class="{{ $filters['subId'] == $s->id ? 'on' : '' }}">{{ $s->name }}</a>
        @endforeach
    </div>
@endif

@if ($items->isEmpty())
    <div class="empty">
        <i class="fa-solid fa-magnifying-glass"></i>
        <h2>No products found</h2>
        <p class="muted">Try another word, or <a href="{{ route('shop') }}">see all products</a>.</p>
    </div>
@else
    <div class="grid">
        @foreach ($items as $p)
            @include('shop._card', ['p' => $p])
        @endforeach
    </div>
    @include('shop._pager', ['paginator' => $items])
@endif
@endsection
