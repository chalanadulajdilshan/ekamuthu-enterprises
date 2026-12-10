@extends('shop.layout')

@section('title', 'Home')
@section('main-class', 'home')

@section('content')
@php
    $rentOn = \App\Services\RentCatalog::enabled() && $rentCategories->isNotEmpty();
    $rentCount = (int) $rentCategories->sum('count');
    $tagline = $settings['site_tagline'] ?: ($rentOn
        ? 'Hardware, building materials and tools, plus equipment for rent.'
        : 'Hardware, building materials and tools.');
    $phone = $company->phone;
    $wa = wa_number($settings['site_whatsapp']);
    $address = $company->address;
    $hours = trim((string) $settings['site_hours']);
@endphp

{{-- ---------------------------------------------------------------- hero --}}
<section class="hero">
    <div class="wrap hero-row">
        <div class="hero-text">
            <span class="eyebrow">Welcome to</span>
            <h1>{{ $company->name }}</h1>
            <p class="lead">{{ $tagline }}</p>
            <div class="hero-cta">
                <a class="btn-primary" href="{{ route('shop') }}"><i class="fa-solid fa-boxes-stacked"></i> Browse products</a>
                @if ($rentOn)
                    <a class="btn-ghost" href="{{ route('shop.rent') }}"><i class="fa-solid fa-truck-pickup"></i> Equipment for rent</a>
                @endif
            </div>
            @if ($address !== '' || $hours !== '' || $phone !== '')
                <p class="hero-meta">
                    @if ($address !== '')<span><i class="fa-solid fa-location-dot"></i> {{ $address }}</span>@endif
                    @if ($phone !== '')<span><i class="fa-solid fa-phone"></i> {{ implode(' / ', $company->phones) }}</span>@endif
                    @if ($hours !== '')<span><i class="fa-solid fa-clock"></i> {{ $hours }}</span>@endif
                </p>
            @endif
        </div>
        <div class="hero-stats">
            <div class="stat"><b>{{ number_format($stats->products) }}</b><span>Products</span></div>
            <div class="stat"><b>{{ number_format($categories->count()) }}</b><span>Categories</span></div>
            @if ($stats->brands >= 5)
                <div class="stat"><b>{{ number_format($stats->brands) }}</b><span>Brands</span></div>
            @endif
            @if ($rentOn)
                <div class="stat"><b>{{ number_format($rentCount) }}</b><span>Rent items</span></div>
            @endif
        </div>
    </div>
</section>

{{-- ---------------------------------------------------------------- categories --}}
@if ($categories->isNotEmpty())
    <section class="wrap block">
        <div class="block-head">
            <h2>Shop by category</h2>
            <a href="{{ route('shop') }}">All products <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <div class="cat-grid">
            @foreach ($categories as $c)
                <a class="cat-tile" href="{{ route('shop', ['category' => $c->id]) }}">
                    <span class="cat-icon"><i class="fa-solid {{ $c->icon ?: 'fa-box' }}"></i></span>
                    <b>{{ $c->name }}</b>
                    <small>{{ number_format($c->count) }} items</small>
                </a>
            @endforeach
            @if ($rentOn)
                <a class="cat-tile rent" href="{{ route('shop.rent') }}">
                    <span class="cat-icon"><i class="fa-solid fa-truck-pickup"></i></span>
                    <b>Equipment for rent</b>
                    <small>{{ number_format($rentCount) }} items</small>
                </a>
            @endif
        </div>
    </section>
@endif

{{-- ---------------------------------------------------------------- featured --}}
@if ($featured->isNotEmpty())
    <section class="wrap block">
        <div class="block-head">
            <h2>Featured products</h2>
            <a href="{{ route('shop') }}">See all <i class="fa-solid fa-arrow-right"></i></a>
        </div>
        <div class="grid">
            @foreach ($featured as $p)
                @include('shop._card', ['p' => $p])
            @endforeach
        </div>
    </section>
@endif

{{-- ---------------------------------------------------------------- rent --}}
@if ($rentOn)
    <section class="band">
        <div class="wrap block">
            <div class="block-head">
                <div>
                    <h2>Equipment for rent</h2>
                    <p class="muted">Daily and monthly rates. Check availability and book by phone or WhatsApp.</p>
                </div>
                <a href="{{ route('shop.rent') }}">All rent equipment <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <div class="pills">
                @foreach ($rentCategories as $c)
                    <a href="{{ route('shop.rent', ['category' => $c->id]) }}">{{ $c->name }} <small>{{ $c->count }}</small></a>
                @endforeach
            </div>
            @if ($rentItems->isNotEmpty())
                <div class="grid">
                    @foreach ($rentItems as $r)
                        @include('shop._rent-card', ['r' => $r])
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endif

{{-- ---------------------------------------------------------------- about --}}
<section class="wrap block about">
    <div class="about-text">
        <h2>About {{ $company->name }}</h2>
        @if (trim((string) $settings['site_about']) !== '')
            @foreach (preg_split('/\R{2,}/', trim($settings['site_about'])) as $para)
                <p>{!! nl2br(e($para)) !!}</p>
            @endforeach
        @else
            <p>{{ $tagline }} Browse what we stock below, then visit the store or contact us to buy.</p>
        @endif
    </div>
    <ul class="why">
        <li><i class="fa-solid fa-boxes-stacked"></i><div><b>Wide range</b><span>{{ number_format($stats->products) }} products across {{ $categories->count() }} categories.</span></div></li>
        @if ($stats->brands >= 5)
            <li><i class="fa-solid fa-tags"></i><div><b>Trusted brands</b><span>Products from {{ number_format($stats->brands) }} brands.</span></div></li>
        @endif
        @if ($rentOn)
            <li><i class="fa-solid fa-truck-pickup"></i><div><b>Equipment rental</b><span>{{ number_format($rentCount) }} items for rent by the day or month.</span></div></li>
        @endif
        <li><i class="fa-solid fa-store"></i><div><b>Visit or call</b><span>See current stock online, then buy in store.</span></div></li>
    </ul>
</section>

{{-- ---------------------------------------------------------------- brands --}}
@php $realBrands = $brands->filter(fn ($b) => real_brand($b->name)); @endphp
@if ($realBrands->isNotEmpty())
    <section class="wrap block">
        <div class="block-head"><h2>Brands we carry</h2></div>
        <div class="brand-row">
            @foreach ($realBrands as $b)
                <a href="{{ route('shop', ['brand' => $b->id]) }}">{{ $b->name }}</a>
            @endforeach
        </div>
    </section>
@endif

{{-- ---------------------------------------------------------------- contact strip --}}
@if ($phone !== '' || $wa !== '')
    <section class="cta">
        <div class="wrap cta-row">
            <div>
                <h2>Looking for something?</h2>
                <p>Ask us about price, stock or renting. We are happy to help.</p>
            </div>
            <div class="cta-btns">
                @if ($wa !== '')
                    <a class="btn-wa" href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp us</a>
                @endif
                @if ($phone !== '')
                    <a class="btn-light" href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><i class="fa-solid fa-phone"></i> {{ $phone }}</a>
                @endif
            </div>
        </div>
    </section>
@endif
@endsection
