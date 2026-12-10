@extends('shop.layout')

@section('title', 'Equipment Hire & Hardware')
@section('main-class', 'home')

@section('content')
@php
    $rentOn = \App\Services\RentCatalog::enabled() && $rentCategories->isNotEmpty();
    $rentCount = (int) $rentCategories->sum('count');
    $tagline = $settings['site_tagline'] ?: ($rentOn
        ? 'Construction equipment for hire and hardware supplies, all under one roof.'
        : 'Hardware, building materials and tools, all under one roof.');
    $phone = $company->phone;
    $tel = preg_replace('/[^0-9+]/', '', $phone);
    $wa = wa_number($settings['site_whatsapp']);
    $address = $company->address;
    $hours = trim((string) $settings['site_hours']);
    $photos = $rentItems->filter(fn ($r) => $r->image_url)->take(4)->values();
    // Biggest equipment types first; catch-all groups like "Other Items" go last.
    $topTypes = $rentCategories->sortBy([
        fn ($a, $b) => (int) (bool) preg_match('/^(other|misc)/i', $a->name) <=> (int) (bool) preg_match('/^(other|misc)/i', $b->name),
        fn ($a, $b) => $b->count <=> $a->count,
    ])->take(11)->values();
    $split = fn ($n) => \App\Services\RentCatalog::splitName((string) $n);
    $typeIcon = fn ($n) => \App\Services\RentCatalog::icon((string) $n);
@endphp

{{-- ================================================================ HERO --}}
<section class="h-hero">
    <div class="wrap h-hero-row">
        <div class="h-hero-text">
            <span class="h-eyebrow"><i class="fa-solid fa-helmet-safety"></i> {{ $rentOn ? 'Equipment Hire & Hardware' : 'Hardware & Building Supplies' }}</span>
            <h1>{{ $company->name }}</h1>
            @if ($rentOn)
                <p class="h-si" lang="si">ඉදිකිරීම් උපකරණ කුලියට සහ හාඩ්වෙයාර් භාණ්ඩ එකම තැනකින්</p>
            @endif
            <p class="h-lead">{{ $tagline }}</p>
            <div class="h-cta">
                @if ($rentOn)
                    <a class="h-btn h-btn-yellow" href="{{ route('shop.rent') }}"><i class="fa-solid fa-truck-pickup"></i> Equipment for hire</a>
                    <a class="h-btn h-btn-outline" href="{{ route('shop') }}"><i class="fa-solid fa-boxes-stacked"></i> Shop hardware</a>
                @else
                    <a class="h-btn h-btn-yellow" href="{{ route('shop') }}"><i class="fa-solid fa-boxes-stacked"></i> Browse products</a>
                @endif
            </div>
            <ul class="h-contact">
                @if ($phone !== '')
                    <li><i class="fa-solid fa-phone-volume"></i><a href="tel:{{ $tel }}">{{ implode(' / ', $company->phones) }}</a></li>
                @endif
                @if ($address !== '')
                    <li><i class="fa-solid fa-location-dot"></i>{{ $address }}</li>
                @endif
                @if ($hours !== '')
                    <li><i class="fa-solid fa-clock"></i>{{ $hours }}</li>
                @endif
            </ul>
        </div>

        @if ($photos->count() >= 2)
            <div class="h-collage h-collage-{{ $photos->count() }}" aria-hidden="true">
                @foreach ($photos as $i => $r)
                    <a class="h-shot" href="{{ route('shop.rent.item', $r->id) }}" tabindex="-1">
                        <img src="{{ $r->image_url }}" alt="" loading="{{ $i < 2 ? 'eager' : 'lazy' }}" onerror="this.parentNode.remove()">
                        <span>{{ $split($r->category ?: $r->name)[0] }}</span>
                    </a>
                @endforeach
            </div>
        @else
            <div class="h-badge-card">
                <i class="fa-solid fa-helmet-safety"></i>
                <b>{{ number_format($stats->products) }}</b>
                <span>hardware products</span>
            </div>
        @endif
    </div>
    <div class="h-tape" aria-hidden="true"></div>
</section>

{{-- ================================================================ STATS --}}
<section class="wrap h-stats-wrap">
    <div class="h-stats">
        @if ($rentOn)
            <div><b>{{ number_format($rentCount) }}</b><span>Items for hire</span></div>
            <div><b>{{ number_format($rentCategories->count()) }}</b><span>Equipment types</span></div>
        @endif
        <div><b>{{ number_format($stats->products) }}</b><span>Hardware products</span></div>
        <div><b>{{ number_format($categories->count()) }}</b><span>Product categories</span></div>
    </div>
</section>

{{-- ================================================================ SERVICES --}}
<section class="wrap h-block">
    <div class="h-head center">
        <span class="h-kicker">What we do</span>
        <h2>Everything for your building site</h2>
    </div>
    <div class="h-services {{ $rentOn ? '' : 'single' }}">
        @if ($rentOn)
            <article class="h-service">
                <span class="h-service-icon yellow"><i class="fa-solid fa-truck-pickup"></i></span>
                <h3>Equipment hire <small lang="si">උපකරණ කුලියට</small></h3>
                <p>Construction equipment and tools for hire by the day or by the month.</p>
                <ul>
                    @foreach ($topTypes->take(5) as $c)
                        <li><i class="fa-solid fa-check"></i> {{ $split($c->name)[0] }}</li>
                    @endforeach
                </ul>
                <a href="{{ route('shop.rent') }}" class="h-link">See all {{ number_format($rentCount) }} hire items <i class="fa-solid fa-arrow-right"></i></a>
            </article>
        @endif
        <article class="h-service">
            <span class="h-service-icon blue"><i class="fa-solid fa-store"></i></span>
            <h3>Hardware store <small lang="si">හාඩ්වෙයාර්</small></h3>
            <p>Building materials, tools and fittings for builders, contractors and homeowners.</p>
            <ul>
                @foreach ($categories->sortByDesc('count')->take(5) as $c)
                    <li><i class="fa-solid fa-check"></i> {{ $c->name }}</li>
                @endforeach
            </ul>
            <a href="{{ route('shop') }}" class="h-link">Browse {{ number_format($stats->products) }} products <i class="fa-solid fa-arrow-right"></i></a>
        </article>
    </div>
</section>

{{-- ================================================================ EQUIPMENT HIRE --}}
@if ($rentOn)
    <section class="h-dark">
        <div class="wrap h-block">
            <div class="h-head">
                <div>
                    <span class="h-kicker">Equipment hire</span>
                    <h2>What do you need to hire?</h2>
                </div>
                <a href="{{ route('shop.rent') }}" class="h-link light">All {{ $rentCategories->count() }} types <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <div class="h-types">
                @foreach ($topTypes as $c)
                    @php [$en, $si] = $split($c->name); @endphp
                    <a class="h-type" href="{{ route('shop.rent', ['category' => $c->id]) }}">
                        <i class="fa-solid {{ $typeIcon($en) }}"></i>
                        <b>{{ $en }}</b>
                        @if ($si !== '')
                            <span lang="si">{{ $si }}</span>
                        @endif
                        <small>{{ $c->count }} {{ $c->count == 1 ? 'item' : 'items' }}</small>
                    </a>
                @endforeach
                @if ($rentCategories->count() > $topTypes->count())
                    <a class="h-type more" href="{{ route('shop.rent') }}">
                        <i class="fa-solid fa-ellipsis"></i>
                        <b>View all</b>
                        <span>{{ $rentCategories->count() - $topTypes->count() }} more types</span>
                    </a>
                @endif
            </div>

            @if ($rentItems->isNotEmpty())
                <div class="h-subhead">
                    <h3>Popular equipment</h3>
                    <a href="{{ route('shop.rent') }}" class="h-link light">See all <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="grid">
                    @foreach ($rentItems as $r)
                        @include('shop._rent-card', ['r' => $r])
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    {{-- ============================================================ HOW HIRING WORKS --}}
    <section class="wrap h-block">
        <div class="h-head center">
            <span class="h-kicker">Hiring is easy</span>
            <h2>How to hire equipment</h2>
        </div>
        <ol class="h-steps">
            <li>
                <span class="h-step-no">1</span>
                <i class="fa-solid fa-magnifying-glass"></i>
                <h3>Choose</h3>
                <p>Browse the equipment and check the daily or monthly rate.</p>
            </li>
            <li>
                <span class="h-step-no">2</span>
                <i class="fa-solid fa-phone-volume"></i>
                <h3>Call to book</h3>
                <p>Call{{ $wa !== '' ? ' or WhatsApp' : '' }} us to check availability for your dates.</p>
            </li>
            <li>
                <span class="h-step-no">3</span>
                <i class="fa-solid fa-truck-ramp-box"></i>
                <h3>Collect &amp; return</h3>
                <p>Collect the equipment and return it when the job is done. A refundable deposit may apply.</p>
            </li>
        </ol>
    </section>
@endif

{{-- ================================================================ HARDWARE --}}
@if ($categories->isNotEmpty())
    <section class="h-soft">
        <div class="wrap h-block">
            <div class="h-head">
                <div>
                    <span class="h-kicker">Hardware store</span>
                    <h2>Shop by category</h2>
                </div>
                <a href="{{ route('shop') }}" class="h-link">All products <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <div class="cat-grid">
                @foreach ($categories as $c)
                    <a class="cat-tile" href="{{ route('shop', ['category' => $c->id]) }}">
                        <span class="cat-icon"><i class="fa-solid {{ $c->icon ?: 'fa-box' }}"></i></span>
                        <b>{{ $c->name }}</b>
                        <small>{{ number_format($c->count) }} items</small>
                    </a>
                @endforeach
            </div>

            @if ($featured->isNotEmpty())
                <div class="h-subhead">
                    <h3>Featured products</h3>
                    <a href="{{ route('shop') }}" class="h-link">See all <i class="fa-solid fa-arrow-right"></i></a>
                </div>
                <div class="grid">
                    @foreach ($featured as $p)
                        @include('shop._card', ['p' => $p])
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endif

{{-- ================================================================ ABOUT + VISIT --}}
<section class="wrap h-block h-about">
    <div>
        <span class="h-kicker">About us</span>
        <h2>{{ $company->name }}</h2>
        @if (trim((string) $settings['site_about']) !== '')
            @foreach (preg_split('/\R{2,}/', trim($settings['site_about'])) as $para)
                <p>{!! nl2br(e($para)) !!}</p>
            @endforeach
        @else
            <p>{{ $tagline }}</p>
            <p>Browse what we have online, then call or visit us to buy or to book equipment.</p>
        @endif
        <ul class="h-why">
            @if ($rentOn)
                <li><i class="fa-solid fa-truck-pickup"></i> {{ number_format($rentCount) }} items for hire</li>
                <li><i class="fa-solid fa-hand-holding-dollar"></i> Daily and monthly hire rates</li>
            @endif
            <li><i class="fa-solid fa-boxes-stacked"></i> {{ number_format($stats->products) }} hardware products</li>
            <li><i class="fa-solid fa-store"></i> Hire and hardware in one place</li>
        </ul>
    </div>
    <div class="h-visit">
        @if ($address !== '')
            <iframe class="h-map" title="Map: {{ $address }}" loading="lazy" referrerpolicy="no-referrer-when-downgrade"
                    src="https://maps.google.com/maps?q={{ rawurlencode($company->name.', '.$address) }}&z=15&output=embed"></iframe>
        @endif
        <div class="h-visit-body">
            <h3>Visit or contact us</h3>
            <ul>
                @if ($address !== '')
                    <li><i class="fa-solid fa-location-dot"></i> {{ $address }}</li>
                @endif
                @foreach ($company->phones as $ph)
                    <li><i class="fa-solid fa-phone"></i> <a href="tel:{{ preg_replace('/[^0-9+]/', '', $ph) }}">{{ $ph }}</a></li>
                @endforeach
                @if ($company->email !== '')
                    <li><i class="fa-solid fa-envelope"></i> <a href="mailto:{{ $company->email }}">{{ $company->email }}</a></li>
                @endif
                @if ($hours !== '')
                    <li><i class="fa-solid fa-clock"></i> {{ $hours }}</li>
                @endif
            </ul>
            @if ($address !== '')
                <a class="h-link" target="_blank" rel="noopener" href="https://www.google.com/maps/search/?api=1&query={{ rawurlencode($company->name.', '.$address) }}">Get directions <i class="fa-solid fa-arrow-up-right-from-square"></i></a>
            @endif
        </div>
    </div>
</section>

{{-- ================================================================ CALL TO ACTION --}}
@if ($phone !== '' || $wa !== '')
    <section class="h-cta-band">
        <div class="wrap h-cta-row">
            <div>
                <h2>{{ $rentOn ? 'Need equipment for your next job?' : 'Looking for something?' }}</h2>
                <p>Call us for prices and availability. <span lang="si">අදම අමතන්න.</span></p>
            </div>
            <div class="h-cta-btns">
                @if ($phone !== '')
                    <a class="h-btn h-btn-dark" href="tel:{{ $tel }}"><i class="fa-solid fa-phone"></i> {{ $phone }}</a>
                @endif
                @if ($wa !== '')
                    <a class="h-btn h-btn-wa" href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener"><i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                @endif
            </div>
        </div>
    </section>
@endif
@endsection
