<div class="stats">
    <div class="stat"><small>Items</small><b>{{ number_format($summary->items ?? 0) }}</b></div>
    <div class="stat"><small>In stock</small><b style="color:var(--green-600)">{{ number_format($summary->in_count ?? 0) }}</b></div>
    <div class="stat"><small>Low stock</small><b style="color:var(--amber-600)">{{ number_format($summary->low_count ?? 0) }}</b></div>
    <div class="stat"><small>Out of stock</small><b style="color:var(--red-600)">{{ number_format($summary->out_count ?? 0) }}</b></div>
    <div class="stat"><small>Stock value (selling)</small><b>{{ $settings['currency'] }} {{ number_format($summary->retail_value ?? 0, 2) }}</b></div>
</div>

<div class="table-wrap">
    <table class="table">
        <thead>
        <tr>
            <th>Code</th><th>Item</th><th>Category</th><th>Brand</th><th class="num">Price</th>
            <th class="num">In stock</th>
            @foreach ($otherBranches as $ob)<th class="num" title="{{ $ob->name }}">{{ $ob->code ?: $ob->name }}</th>@endforeach
        </tr>
        </thead>
        <tbody>
        @forelse ($items as $p)
            @php($state = $p->stock <= 0 ? 'red' : ($p->stock <= $p->reorder_level ? 'amber' : 'green'))
            <tr>
                <td><b>{{ $p->code }}</b></td>
                <td>{{ $p->name }}@if ($p->barcode && $p->barcode !== $p->code)<br><small class="muted">{{ $p->barcode }}</small>@endif</td>
                <td>{{ $p->category }}@if ($p->sub_category)<br><small class="muted">{{ $p->sub_category }}</small>@endif</td>
                <td>{{ $p->brand ?? '—' }}</td>
                <td class="num">{{ money($p->sell_price) }}</td>
                <td class="num"><span class="badge badge-{{ $state }}">{{ qty($p->stock) }} {{ $p->unit }}</span></td>
                @foreach ($otherBranches as $ob)
                    <td class="num muted">{{ qty($others[$p->id][$ob->id] ?? 0) }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td colspan="{{ 6 + $otherBranches->count() }}" class="empty">No items match.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $items->links() }}
