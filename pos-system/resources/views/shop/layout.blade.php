<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Products') · {{ $settings['store_name'] }}</title>
    <meta name="description" content="@yield('description', 'Browse the products available at '.$settings['store_name'].'.')">
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/all.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shop.css') }}?v={{ filemtime(public_path('css/shop.css')) }}">
</head>
<body>
@php
    $phone = trim((string) $settings['store_phone']);
    $address = trim((string) $settings['store_address']);
@endphp
<header class="top">
    <div class="wrap top-row">
        <a class="logo" href="{{ route('shop') }}">
            @if (file_exists(public_path('images/logo.png')))
                <img src="{{ asset('images/logo.png') }}" alt="{{ $settings['store_name'] }}">
            @else
                <span class="logo-mark"><i class="fa-solid fa-screwdriver-wrench"></i></span>
                <span class="logo-name">{{ $settings['store_name'] }}</span>
            @endif
        </a>
        <form class="search" method="get" action="{{ route('shop') }}" role="search">
            <i class="fa-solid fa-magnifying-glass"></i>
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search products, codes, brands…" aria-label="Search products">
            @if (request('category'))<input type="hidden" name="category" value="{{ request('category') }}">@endif
            <button type="submit">Search</button>
        </form>
        @if ($phone !== '')
            <a class="call" href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><i class="fa-solid fa-phone"></i><span>{{ $phone }}</span></a>
        @endif
    </div>
    <nav class="cats-bar" aria-label="Categories">
        <div class="wrap cats-scroll">
            <a href="{{ route('shop') }}" class="{{ request()->routeIs('shop') && ! request('category') ? 'on' : '' }}">All products</a>
            @foreach ($categories as $c)
                <a href="{{ route('shop', ['category' => $c->id]) }}" class="{{ (int) request('category') == $c->id || (isset($item) && $item->category_id == $c->id) ? 'on' : '' }}">{{ $c->name }}</a>
            @endforeach
        </div>
    </nav>
</header>

<main class="wrap main">
    @yield('content')
</main>

<footer class="foot">
    <div class="wrap foot-row">
        <div>
            <b>{{ $settings['store_name'] }}</b>
            @if ($address !== '')<div><i class="fa-solid fa-location-dot"></i> {{ $address }}</div>@endif
            @if ($phone !== '')<div><i class="fa-solid fa-phone"></i> {{ $phone }}</div>@endif
        </div>
        <div class="foot-note">Prices and availability can change. Visit or call the store to buy.</div>
    </div>
</footer>
</body>
</html>
