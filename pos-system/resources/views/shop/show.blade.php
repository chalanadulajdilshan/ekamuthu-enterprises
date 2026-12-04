@extends('shop.layout')

@section('title', $item->name)
@section('description', $item->name.' – '.$item->category.' at '.$settings['store_name'].'.')

@section('content')
@php
    $cur = $settings['currency'] ?: 'LKR';
    $phone = trim((string) $settings['store_phone']);
@endphp

<nav class="crumbs" aria-label="Breadcrumb">
    <a href="{{ route('shop') }}">All products</a>
    <i class="fa-solid fa-chevron-right"></i>
    <a href="{{ route('shop', ['category' => $item->category_id]) }}">{{ $item->category }}</a>
    @if ($item->sub_category)
        <i class="fa-solid fa-chevron-right"></i>
        <a href="{{ route('shop', ['category' => $item->category_id, 'sub' => $item->sub_category_id]) }}">{{ $item->sub_category }}</a>
    @endif
</nav>

<section class="detail">
    <div class="detail-img">
        @if ($item->image)
            <img src="{{ asset('uploads/'.$item->image) }}" alt="{{ $item->name }}" onerror="this.remove()">
        @endif
        <i class="fa-solid fa-box-open ph" aria-hidden="true"></i>
    </div>

    <div class="detail-info">
        @if ($item->brand)<div class="meta">{{ $item->brand }}</div>@endif
        <h1>{{ $item->name }}</h1>
        <div class="code">Item code: {{ $item->code }}</div>

        <div class="big-price">
            @if ((float) $item->sell_price > 0)
                {{ $cur }} {{ money($item->sell_price) }} <small>per {{ $item->unit }}</small>
            @else
                <span class="ask">Ask for price</span>
            @endif
        </div>

        @if ($item->in_stock)
            <span class="avail in"><i class="fa-solid fa-circle-check"></i> In stock</span>
        @else
            <span class="avail out"><i class="fa-solid fa-circle-xmark"></i> Out of stock</span>
        @endif

        @if ($units->isNotEmpty())
            <table class="units">
                <thead><tr><th>Pack</th><th>Contains</th><th>Price</th></tr></thead>
                <tbody>
                <tr><td>{{ $item->unit }}</td><td>1 {{ $item->unit }}</td><td>{{ $cur }} {{ money($item->sell_price) }}</td></tr>
                @foreach ($units as $u)
                    <tr><td>{{ $u->name }}</td><td>{{ qty($u->factor, 4) }} {{ $item->unit }}</td><td>{{ $cur }} {{ money($u->price) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif

        <dl class="facts">
            <dt>Category</dt><dd>{{ $item->category }}@if ($item->sub_category) · {{ $item->sub_category }}@endif</dd>
            @if ($item->brand)<dt>Brand</dt><dd>{{ $item->brand }}</dd>@endif
            <dt>Sold by</dt><dd>{{ $item->unit }}</dd>
        </dl>

        <div class="note">
            <i class="fa-solid fa-store"></i>
            <div>
                Online ordering is not available yet. Visit the store
                @if ($phone !== '')
                    or call <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}">{{ $phone }}</a>
                @endif
                to buy this item.
            </div>
        </div>
    </div>
</section>

@if ($related->isNotEmpty())
    <h2 class="section-title">More in {{ $item->category }}</h2>
    <div class="grid">
        @foreach ($related as $p)
            @include('shop._card', ['p' => $p])
        @endforeach
    </div>
@endif
@endsection
