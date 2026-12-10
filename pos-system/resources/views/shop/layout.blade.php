<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Home') · {{ $settings['store_name'] }}</title>
    <meta name="description" content="@yield('description', $settings['site_tagline'] ?: 'Browse the products and rent equipment available at '.$settings['store_name'].'.')">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/all.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shop.css') }}?v={{ filemtime(public_path('css/shop.css')) }}">
</head>
<body>
@php
    $phone = trim((string) $settings['store_phone']);
    $address = trim((string) $settings['store_address']);
    $email = trim((string) $settings['site_email']);
    $hours = trim((string) $settings['site_hours']);
    $wa = wa_number($settings['site_whatsapp']);
    $tel = preg_replace('/[^0-9+]/', '', $phone);
    $rentOn = \App\Services\RentCatalog::enabled();
    $navCats = $categories ?? collect();
@endphp
<header class="top">
    <div class="wrap top-row">
        <a class="logo" href="{{ route('shop.home') }}">
            @if (file_exists(public_path('images/logo.png')))
                <img src="{{ asset('images/logo.png') }}" alt="{{ $settings['store_name'] }}">
            @else
                <span class="logo-mark"><i class="fa-solid fa-screwdriver-wrench"></i></span>
                <span class="logo-name">{{ $settings['store_name'] }}</span>
            @endif
        </a>
        <form class="search" method="get" action="{{ request()->routeIs('shop.rent*') ? route('shop.rent') : route('shop') }}" role="search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" name="q" value="{{ request('q') }}" aria-label="Search"
                   placeholder="{{ request()->routeIs('shop.rent*') ? 'Search rent equipment…' : 'Search products, codes, brands…' }}">
            <button type="submit">Search</button>
        </form>
        @if ($phone !== '')
            <a class="call" href="tel:{{ $tel }}"><i class="fa-solid fa-phone"></i><span>{{ $phone }}</span></a>
        @endif
    </div>
    <nav class="menu" aria-label="Main">
        <div class="wrap menu-row">
            <a href="{{ route('shop.home') }}" class="{{ request()->routeIs('shop.home') ? 'on' : '' }}"><i class="fa-solid fa-house"></i> Home</a>
            <a href="{{ route('shop') }}" class="{{ request()->routeIs('shop', 'shop.item') ? 'on' : '' }}"><i class="fa-solid fa-boxes-stacked"></i> Products</a>
            @if ($rentOn)
                <a href="{{ route('shop.rent') }}" class="{{ request()->routeIs('shop.rent*') ? 'on' : '' }}"><i class="fa-solid fa-truck-pickup"></i> Equipment for Rent</a>
            @endif
            <a href="{{ route('shop.home') }}#contact"><i class="fa-solid fa-location-dot"></i> Contact</a>
        </div>
    </nav>
</header>

<main class="@yield('main-class', 'wrap main')">
    @yield('content')
</main>

<footer class="foot" id="contact">
    <div class="wrap foot-grid">
        <div>
            <b class="foot-title">{{ $settings['store_name'] }}</b>
            @if ($settings['site_tagline'])<p class="foot-text">{{ $settings['site_tagline'] }}</p>@endif
            <ul class="foot-list">
                @if ($address !== '')<li><i class="fa-solid fa-location-dot"></i> {{ $address }}</li>@endif
                @if ($phone !== '')<li><i class="fa-solid fa-phone"></i> <a href="tel:{{ $tel }}">{{ $phone }}</a></li>@endif
                @if ($wa !== '')<li><i class="fa-brands fa-whatsapp"></i> <a href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener">{{ $settings['site_whatsapp'] }}</a></li>@endif
                @if ($email !== '')<li><i class="fa-solid fa-envelope"></i> <a href="mailto:{{ $email }}">{{ $email }}</a></li>@endif
                @if ($hours !== '')<li><i class="fa-solid fa-clock"></i> {{ $hours }}</li>@endif
            </ul>
        </div>
        <div>
            <b class="foot-title">Browse</b>
            <ul class="foot-list">
                <li><a href="{{ route('shop') }}">All products</a></li>
                @foreach ($navCats->take(6) as $c)
                    <li><a href="{{ route('shop', ['category' => $c->id]) }}">{{ $c->name }}</a></li>
                @endforeach
                @if ($rentOn)<li><a href="{{ route('shop.rent') }}">Equipment for rent</a></li>@endif
            </ul>
        </div>
        <div>
            <b class="foot-title">Buying from us</b>
            <p class="foot-text">Online ordering is not available yet. Prices and availability can change, so visit or call the store to buy or to book equipment.</p>
        </div>
    </div>
    <div class="wrap foot-copy">© {{ date('Y') }} {{ $settings['store_name'] }}</div>
</footer>

@if ($wa !== '')
    <a class="wa-float" href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener" aria-label="Chat on WhatsApp"><i class="fa-brands fa-whatsapp"></i></a>
@endif
@stack('scripts')
</body>
</html>
