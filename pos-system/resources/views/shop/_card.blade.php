@php
    $cur = $settings['currency'] ?: 'LKR';
    $brandLabel = real_brand($p->brand); // "Other brand" says nothing to a customer: show the category instead
@endphp
<a class="card" href="{{ route('shop.item', $p->id) }}">
    <div class="thumb">
        @if ($p->image)
            <img src="{{ asset('uploads/'.$p->image) }}" alt="{{ $p->name }}" loading="lazy" onerror="this.remove()">
        @endif
        <i class="fa-solid fa-box-open ph" aria-hidden="true"></i>
        @if ($p->in_stock)
            <span class="tag in">In stock</span>
        @else
            <span class="tag out">Out of stock</span>
        @endif
    </div>
    <div class="info">
        <div class="meta">{{ $brandLabel ?: ($p->sub_category ?: $p->category) }}</div>
        <div class="name">{{ $p->name }}</div>
        <div class="price">
            @if ((float) $p->sell_price > 0)
                {{ $cur }} {{ money($p->sell_price) }} <small>/ {{ $p->unit }}</small>
            @else
                <span class="ask">Price on request</span>
            @endif
        </div>
    </div>
</a>
