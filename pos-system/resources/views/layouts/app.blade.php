<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'POS') · {{ $settings['store_name'] }}</title>
    <link rel="stylesheet" href="{{ asset('vendor/fontawesome/css/all.min.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
    @stack('head')
</head>
<body>
@php $u = auth()->user(); @endphp
<div class="shell">
    <aside class="sidebar">
        <div class="brand">
            @if (file_exists(public_path('images/logo.png')))
                <img src="{{ asset('images/logo.png') }}" alt="Logo" style="max-height:52px;max-width:200px">
            @else
                <div class="brand-mark"><i class="fa-solid fa-code"></i></div>
                <div class="brand-text"><b>SOURCE CODE</b><small>THE EYE OF TECHNOLOGY</small></div>
            @endif
        </div>
        <nav class="nav">
            @php
                // Sidebar link helper: [route, icon, label, active patterns]
                $link = fn ($route, $label, $active = null) => '<a href="'.route($route).'" class="'.(request()->routeIs($active ?? $route) ? 'active' : '').'"><span>'.e($label).'</span></a>';
                $alerts = $u->isAdmin() ? \App\Http\Controllers\StockController::alertCounts($currentBranch->id) : null;
            @endphp
            <a href="{{ route('pos') }}" class="{{ request()->routeIs('pos') ? 'active' : '' }}"><i class="fa-solid fa-cart-shopping"></i><span>POS (Sales)</span></a>
            <a href="{{ route('returns.create') }}" class="{{ request()->routeIs('returns.*') ? 'active' : '' }}"><i class="fa-solid fa-rotate-left"></i><span>Sales Return</span></a>
            <a href="{{ route('drawer.index') }}" class="{{ request()->routeIs('drawer.*') ? 'active' : '' }}"><i class="fa-solid fa-cash-register"></i><span>Cash Drawer</span></a>
            <a href="{{ route('live-stock') }}" class="{{ request()->routeIs('live-stock') ? 'active' : '' }}"><i class="fa-solid fa-layer-group"></i><span>Live Stock</span></a>
            @if ($u->isAdmin())
                <a href="{{ route('products.index') }}" class="{{ request()->routeIs('products.*', 'categories.*', 'sub-categories.*', 'brands.*') ? 'active' : '' }}"><i class="fa-solid fa-boxes-stacked"></i><span>Item Master</span></a>
                <details {{ request()->routeIs('inventory.*', 'stock.*', 'reports.out-of-stock') ? 'open' : '' }}>
                    <summary><i class="fa-solid fa-warehouse"></i><span>Stock</span>
                        @if ($alerts && $alerts->out_count > 0)<span class="nav-badge" title="Out of stock">{{ $alerts->out_count }}</span>@endif
                        <i class="fa-solid fa-chevron-down chev" @if ($alerts && $alerts->out_count > 0) style="margin-left:8px" @endif></i></summary>
                    <div class="sub">
                        {!! $link('inventory.index', 'Inventory', 'inventory.*') !!}
                        {!! $link('stock.adjustments', 'Stock Adjustments') !!}
                        {!! $link('stock.damages', 'Damaged Stock') !!}
                        <a href="{{ route('reports.out-of-stock', ['show' => 'low']) }}" class="{{ request()->routeIs('reports.out-of-stock') ? 'active' : '' }}"><span>Low / Out of Stock</span>
                            @if ($alerts && $alerts->low_count + $alerts->out_count > 0)<span class="nav-badge amber">{{ $alerts->low_count + $alerts->out_count }}</span>@endif</a>
                        {!! $link('stock.valuation', 'Stock Valuation') !!}
                    </div>
                </details>
                <details {{ request()->routeIs('purchases.*', 'purchase-orders.*', 'purchase-returns.*', 'suppliers.*', 'reports.supplier-outstanding', 'reports.price-history') ? 'open' : '' }}>
                    <summary><i class="fa-solid fa-truck-ramp-box"></i><span>Purchasing</span><i class="fa-solid fa-chevron-down chev"></i></summary>
                    <div class="sub">
                        {!! $link('purchase-orders.index', 'Purchase Orders', 'purchase-orders.*') !!}
                        <a href="{{ route('purchases.index') }}" class="{{ request()->routeIs('purchases.index', 'purchases.create', 'purchases.show', 'purchases.labels') ? 'active' : '' }}"><span>GRN (Goods Received)</span></a>
                        <a class="invoice-scanner-nav" href="{{ route('purchases.index', ['scanner' => 1]) }}"
                           @if (request()->routeIs('purchases.index')) data-open="invoiceScanner" @endif><span>AI Invoice Scanner</span></a>
                        {!! $link('purchases.invoices', 'Supplier Invoices') !!}
                        {!! $link('purchase-returns.index', 'Purchase Returns', 'purchase-returns.*') !!}
                        {!! $link('suppliers.index', 'Suppliers', 'suppliers.*') !!}
                        {!! $link('reports.supplier-outstanding', 'Supplier Outstanding') !!}
                        {!! $link('reports.price-history', 'Purchase Price History') !!}
                    </div>
                </details>
            @endif
            <a href="{{ route('stock-in.index') }}" class="{{ request()->routeIs('stock-in.*') ? 'active' : '' }}"><i class="fa-solid fa-barcode"></i><span>Stock In (Scan)</span></a>
            <a href="{{ route('barcodes.index') }}" class="{{ request()->routeIs('barcodes.*') ? 'active' : '' }}"><i class="fa-solid fa-print"></i><span>Print Barcodes</span></a>
            <details {{ request()->routeIs('cash-book.*', 'expenses.*', 'bank.*', 'reports.profit', 'reports.supplier-payments', 'reports.customer-collections') ? 'open' : '' }}>
                <summary><i class="fa-solid fa-book"></i><span>Accounts</span><i class="fa-solid fa-chevron-down chev"></i></summary>
                <div class="sub">
                    {!! $link('cash-book.index', 'Daily Cash Book', 'cash-book.*') !!}
                    {!! $link('expenses.index', 'Business Expenses', 'expenses.*') !!}
                    @if ($u->isAdmin())
                        {!! $link('bank.index', 'Bank Transactions', 'bank.*') !!}
                        {!! $link('reports.profit', 'Profit & Loss') !!}
                        {!! $link('reports.supplier-payments', 'Supplier Payments') !!}
                        {!! $link('reports.customer-collections', 'Customer Collections') !!}
                    @endif
                </div>
            </details>
            <a href="{{ route('customers.index') }}" class="{{ request()->routeIs('customers.*') ? 'active' : '' }}"><i class="fa-solid fa-users"></i><span>Customers</span></a>
            @if ($u->isAdmin())
                <details {{ request()->routeIs('reports.sales', 'reports.bills', 'reports.bill', 'reports.products', 'reports.stock-movement', 'reports.item-movement') ? 'open' : '' }}>
                    <summary><i class="fa-solid fa-chart-column"></i><span>Reports</span><i class="fa-solid fa-chevron-down chev"></i></summary>
                    <div class="sub">
                        {!! $link('reports.sales', 'Sales Summary') !!}
                        {!! $link('reports.bills', 'Bills', ['reports.bills', 'reports.bill']) !!}
                        {!! $link('reports.products', 'Product Sales') !!}
                        {!! $link('reports.stock-movement', 'Stock Movement') !!}
                        {!! $link('reports.item-movement', 'Fast / Slow Moving') !!}
                    </div>
                </details>
                <a href="{{ route('settings') }}" class="{{ request()->routeIs('settings*') ? 'active' : '' }}"><i class="fa-solid fa-gear"></i><span>Settings</span></a>
            @endif
        </nav>
    </aside>

    <div class="nav-backdrop" data-nav-close></div>

    <header class="topbar">
        <button type="button" class="nav-toggle" data-nav-toggle aria-label="Menu"><i class="fa-solid fa-bars"></i></button>
        <h1><i class="fa-solid fa-store"></i> @yield('heading', 'Hardware Store POS')</h1>
        <div class="spacer"></div>

        @if ($u->isAdmin() && $branches->count() > 1)
            <form method="post" action="{{ route('branch.switch') }}" class="pill-select">
                @csrf
                <span class="dot"></span>
                <select name="branch_id" onchange="this.form.submit()" aria-label="Store">
                    @foreach ($branches as $b)
                        <option value="{{ $b->id }}" @selected($b->id === $currentBranch->id)>Store: {{ $b->name }}</option>
                    @endforeach
                </select>
                <i class="fa-solid fa-chevron-down caret"></i>
            </form>
        @else
            <div class="pill-static"><span class="dot"></span> Store: {{ $currentBranch->name }}</div>
        @endif

        @if ($alerts && $alerts->out_count + $alerts->low_count > 0)
            <a class="alert-bell" href="{{ route('reports.out-of-stock', ['show' => 'low']) }}"
               title="{{ $alerts->out_count }} out of stock · {{ $alerts->low_count }} low stock"><i class="fa-solid fa-bell"></i><span class="dot-count">{{ $alerts->out_count + $alerts->low_count }}</span></a>
        @endif
        <div class="user-menu">
            <button type="button" data-dropdown><i class="fa-solid fa-circle-user"></i> <span class="uname">{{ $u->name }}</span> <i class="fa-solid fa-chevron-down" style="font-size:12px"></i></button>
            <div class="dropdown">
                <div class="meta">{{ $u->email }}<br>{{ ucfirst($u->role) }}</div>
                <form method="post" action="{{ route('logout') }}">@csrf<button type="submit"><i class="fa-solid fa-right-from-bracket"></i> Log out</button></form>
            </div>
        </div>
    </header>

    <main class="main">
        @if (session('ok'))
            <div class="alert alert-ok"><i class="fa-solid fa-circle-check"></i> {{ session('ok') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-err"><i class="fa-solid fa-triangle-exclamation"></i> {{ $errors->first() }}</div>
        @endif
        @yield('content')
    </main>

    @hasSection('statusbar')
        <footer class="statusbar">@yield('statusbar')</footer>
    @endif
</div>
<div class="toast-wrap" id="toasts"></div>
<script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}"></script>
<script src="{{ asset('js/scanner.js') }}?v={{ filemtime(public_path('js/scanner.js')) }}" data-lib="{{ asset('vendor/html5-qrcode/html5-qrcode.min.js') }}"></script>
@stack('scripts')
</body>
</html>
