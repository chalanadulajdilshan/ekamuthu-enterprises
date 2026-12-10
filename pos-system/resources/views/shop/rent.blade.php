@extends('shop.layout')

@section('title', ($current->name ?? 'Equipment').' for rent')
@section('description', 'Equipment for rent at '.$settings['store_name'].': daily and monthly rates.')

@section('content')
<div class="shop">
    <details class="side" id="filters">
        <summary class="side-toggle"><i class="fa-solid fa-sliders"></i> Categories</summary>
        <div class="side-body">
            <section class="side-box">
                <h3>Equipment types</h3>
                <ul class="side-list">
                    <li><a href="{{ route('shop.rent', array_filter(['q' => $term])) }}" class="{{ ! $current ? 'on' : '' }}"><span>All equipment</span><small>{{ number_format($rentCategories->sum('count')) }}</small></a></li>
                    @foreach ($rentCategories as $c)
                        <li><a href="{{ route('shop.rent', array_filter(['category' => $c->id, 'q' => $term])) }}" class="{{ $current && $current->id == $c->id ? 'on' : '' }}"><span>{{ $c->name }}</span><small>{{ number_format($c->count) }}</small></a></li>
                    @endforeach
                </ul>
            </section>
            <section class="side-box side-help">
                <h3>How renting works</h3>
                <p>Rates are per day unless marked as a fixed rate. A refundable deposit may apply. Contact us to check dates and book.</p>
            </section>
        </div>
    </details>

    <section class="results">
        <div class="head">
            <div>
                <h1>{{ $current->name ?? 'Equipment for rent' }}</h1>
                <p class="muted">
                    {{ number_format($items->total()) }} {{ $items->total() === 1 ? 'item' : 'items' }}
                    @if ($term !== '')
                        for “{{ $term }}” · <a href="{{ route('shop.rent', array_filter(['category' => $categoryId])) }}">clear search</a>
                    @endif
                </p>
            </div>
        </div>

        @if ($items->isEmpty())
            <div class="empty">
                <i class="fa-solid fa-truck-pickup"></i>
                <h2>No equipment found</h2>
                <p class="muted"><a href="{{ route('shop.rent') }}">See all rent equipment</a></p>
            </div>
        @else
            <div class="grid">
                @foreach ($items as $r)
                    @include('shop._rent-card', ['r' => $r])
                @endforeach
            </div>
            @include('shop._pager', ['paginator' => $items])
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        var d = document.getElementById('filters'), wide = window.matchMedia('(min-width: 900px)');
        var sync = function () { if (wide.matches) d.open = true; };
        sync(); wide.addEventListener('change', sync);
    })();
</script>
@endpush
