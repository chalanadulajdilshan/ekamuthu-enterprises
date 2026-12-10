@extends('shop.layout')

@section('title', $item->name.' for rent')
@section('description', $item->name.' for rent at '.$settings['store_name'].'.')

@section('content')
@php $cur = $settings['currency'] ?: 'LKR'; @endphp

<nav class="crumbs" aria-label="Breadcrumb">
    <a href="{{ route('shop.rent') }}">Equipment for rent</a>
    @if ($item->category)
        <i class="fa-solid fa-chevron-right"></i>
        <a href="{{ route('shop.rent', ['category' => $item->category_id]) }}">{{ $item->category }}</a>
    @endif
</nav>

<section class="detail">
    <div class="detail-img">
        @if ($item->image_url)
            <img src="{{ $item->image_url }}" alt="{{ $item->name }}" onerror="this.remove()">
        @endif
        <i class="fa-solid fa-truck-pickup ph" aria-hidden="true"></i>
    </div>

    <div class="detail-info">
        <div class="meta">For rent{{ $item->category ? ' · '.$item->category : '' }}</div>
        <h1>{{ $item->name }}</h1>
        <div class="code">Item code: {{ $item->code }}</div>

        <div class="rates">
            @if ((float) $item->rent_one_day > 0)
                <div class="rate">
                    <span>{{ $item->is_fixed_rate ? 'Fixed rate' : 'Per day' }}</span>
                    <b>{{ $cur }} {{ money($item->rent_one_day) }}</b>
                </div>
            @endif
            @if ((float) $item->rent_one_month > 0)
                <div class="rate"><span>Per month</span><b>{{ $cur }} {{ money($item->rent_one_month) }}</b></div>
            @endif
            @if ((float) $item->deposit_one_day > 0)
                <div class="rate"><span>Deposit</span><b>{{ $cur }} {{ money($item->deposit_one_day) }}</b></div>
            @endif
            @if ((float) $item->rent_one_day <= 0 && (float) $item->rent_one_month <= 0)
                <div class="rate"><span>Rate</span><b class="ask">On request</b></div>
            @endif
        </div>

        @if ($item->available > 0)
            <span class="avail in"><i class="fa-solid fa-circle-check"></i> Available now</span>
        @else
            <span class="avail out"><i class="fa-solid fa-circle-xmark"></i> All units are on hire right now</span>
        @endif

        <dl class="facts">
            @if ($item->category)<dt>Type</dt><dd>{{ $item->category }}</dd>@endif
            @if ($item->size)<dt>Size</dt><dd>{{ $item->size }}</dd>@endif
        </dl>

        @include('shop._enquire', ['about' => $item->name.' ('.$item->code.') for rent', 'verb' => 'book this equipment'])
    </div>
</section>

@if ($related->isNotEmpty())
    <h2 class="section-title">More {{ $item->category ? $item->category.' ' : '' }}for rent</h2>
    <div class="grid">
        @foreach ($related as $r)
            @include('shop._rent-card', ['r' => $r])
        @endforeach
    </div>
@endif
@endsection
