@php $cur = $settings['currency'] ?: 'LKR'; @endphp
<a class="card" href="{{ route('shop.item', $p->id) }}">
    <div class="thumb">
        @if ($p->image)
            <img src="{{ asset('uploads/'.$p->image) }}" alt="{{ $p->name }}" loading="lazy"
                 onerror="this.remove()">
        @endif
        <i class="fa-solid fa-box-open ph" aria-hidden="true"></i>
        @unless ($p->in_stock)<span class="tag out">Out of stock</span>@endunless
    </div>
    <div class="info">
        <div class="meta">{{ $p->brand ?: $p->category }}</div>
        <div class="name">{{ $p->name }}</div>
        <div class="price">
            @if ((float) $p->sell_price > 0)
                {{ $cur }} {{ money($p->sell_price) }} <small>/ {{ $p->unit }}</small>
            @else
                <span class="ask">Ask for price</span>
            @endif
        </div>
    </div>
</a>
