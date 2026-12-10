@php $cur = $settings['currency'] ?: 'LKR'; @endphp
<a class="card" href="{{ route('shop.rent.item', $r->id) }}">
    <div class="thumb">
        @if ($r->image_url)
            <img src="{{ $r->image_url }}" alt="{{ $r->name }}" loading="lazy" onerror="this.remove()">
        @endif
        <i class="fa-solid fa-truck-pickup ph" aria-hidden="true"></i>
        @if ($r->available > 0)
            <span class="tag in">Available</span>
        @else
            <span class="tag out">All on hire</span>
        @endif
    </div>
    <div class="info">
        <div class="meta">{{ $r->category ?: 'Equipment' }}@if ($r->size) · {{ $r->size }}@endif</div>
        <div class="name">{{ $r->name }}</div>
        <div class="price">
            @if ((float) $r->rent_one_day > 0)
                {{ $cur }} {{ money($r->rent_one_day) }} <small>{{ $r->is_fixed_rate ? 'fixed rate' : '/ day' }}</small>
            @elseif ((float) $r->rent_one_month > 0)
                {{ $cur }} {{ money($r->rent_one_month) }} <small>/ month</small>
            @else
                <span class="ask">Rate on request</span>
            @endif
        </div>
    </div>
</a>
