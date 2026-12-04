@if ($paginator->hasPages())
    @php
        $cur = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = collect([1, $last, $cur - 2, $cur - 1, $cur, $cur + 1, $cur + 2])
            ->filter(fn ($n) => $n >= 1 && $n <= $last)->unique()->sort()->values();
    @endphp
    <nav class="pager" aria-label="Pages">
        @if ($paginator->onFirstPage())
            <span class="dis"><i class="fa-solid fa-chevron-left"></i></span>
        @else
            <a href="{{ $paginator->previousPageUrl() }}" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>
        @endif
        @foreach ($pages as $i => $n)
            @if ($i > 0 && $n - $pages[$i - 1] > 1)<span class="gap">…</span>@endif
            @if ($n === $cur)
                <span class="on" aria-current="page">{{ $n }}</span>
            @else
                <a href="{{ $paginator->url($n) }}">{{ $n }}</a>
            @endif
        @endforeach
        @if ($paginator->hasMorePages())
            <a href="{{ $paginator->nextPageUrl() }}" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>
        @else
            <span class="dis"><i class="fa-solid fa-chevron-right"></i></span>
        @endif
    </nav>
@endif
