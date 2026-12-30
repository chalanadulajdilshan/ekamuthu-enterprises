@extends('layouts.app')
@section('title', 'Item Master')

@section('content')
@if (request()->filled('invoice_product_created'))
<script>
localStorage.setItem('pos.invoiceScan.createdProduct', JSON.stringify({
    code: @json(request('invoice_product_created')),
    name: @json(request('invoice_product_created_name')),
}));
</script>
@endif
<div class="page-head">
    <h2>Item Master</h2>
    <div class="spacer"></div>
    <a href="{{ route('categories.index') }}" class="btn"><i class="fa-solid fa-tags"></i> Categories</a>
    <a href="{{ route('sub-categories.index') }}" class="btn"><i class="fa-solid fa-sitemap"></i> Sub Categories</a>
    <a href="{{ route('brands.index') }}" class="btn"><i class="fa-solid fa-copyright"></i> Brands</a>
    <a href="{{ route('products.create') }}" class="btn btn-primary"><i class="fa-solid fa-plus"></i> New Item</a>
</div>

<div class="card card-pad">
    <form class="filters" method="get" id="item-filters">
        <input class="input" name="q" value="{{ request('q') }}" placeholder="Name, code or barcode..." style="min-width:260px" autocomplete="off" autofocus>
        <select class="input" name="category" data-live>
            <option value="">All categories</option>
            @foreach ($categories as $c)
                <option value="{{ $c->id }}" @selected(request('category') == $c->id)>{{ $c->name }}</option>
            @endforeach
        </select>
        <select class="input" name="status" data-live>
            <option value="">Active</option>
            <option value="inactive" @selected(request('status') === 'inactive')>Inactive</option>
            <option value="all" @selected(request('status') === 'all')>All</option>
        </select>
        <button class="btn btn-primary"><i class="fa-solid fa-filter"></i> Filter</button>
        @if (request()->hasAny(['q', 'category', 'status']))<a class="btn btn-ghost" href="{{ route('products.index') }}">Reset</a>@endif
    </form>

    <div id="item-results">
    <div class="table-wrap">
        <table class="table">
            <thead><tr><th>Code</th><th>Name</th><th>Category</th><th>Brand</th><th>Barcode</th><th class="num">Cost</th><th class="num">Price</th><th class="num">Stock</th><th class="num">Re-order</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @forelse ($products as $p)
                <tr>
                    <td><b>{{ $p->code }}</b></td>
                    <td>{{ $p->name }}</td>
                    <td>{{ $p->category }}@if ($p->sub_category)<div class="muted" style="font-size:12px">{{ $p->sub_category }}</div>@endif</td>
                    <td>{{ $p->brand ?? '—' }}</td>
                    <td class="muted">{{ $p->barcode }}</td>
                    <td class="num">{{ number_format($p->cost_price, 2) }}</td>
                    <td class="num"><b>{{ number_format($p->sell_price, 2) }}</b></td>
                    @php($state = $p->stock <= 0 ? 'red' : ($p->stock <= $p->reorder_level ? 'amber' : 'green'))
                    <td class="num"><span class="badge badge-{{ $state }}">{{ qty($p->stock, 3) }}</span> <small class="muted">{{ $p->unit }}</small></td>
                    <td class="num">{{ qty($p->reorder_level, 3) }}</td>
                    <td>{!! $p->is_active ? '<span class="badge badge-green">Active</span>' : '<span class="badge badge-gray">Inactive</span>' !!}</td>
                    <td style="white-space:nowrap;text-align:right">
                        <a class="btn btn-sm" href="{{ route('inventory.movements', $p->id) }}" title="Stock history"><i class="fa-solid fa-clock-rotate-left"></i></a>
                        <a class="btn btn-sm" href="{{ route('products.edit', $p->id) }}"><i class="fa-solid fa-pen"></i></a>
                        <form method="post" action="{{ route('products.destroy', $p->id) }}" style="display:inline" data-confirm="Delete {{ $p->name }}?">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm"><i class="fa-regular fa-trash-can" style="color:var(--red-600)"></i></button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="11" class="empty">No items found.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $products->links() }}
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
  // Live search: refresh the item list as the user types (no Filter click needed).
  const form = document.getElementById('item-filters');
  const results = document.getElementById('item-results');
  const q = form.querySelector('[name=q]');
  let timer, ctrl;

  // Keep the cursor at the end of any pre-filled search text.
  q.setSelectionRange(q.value.length, q.value.length);

  async function load(url) {
    if (ctrl) ctrl.abort();
    ctrl = new AbortController();
    results.style.opacity = '.55';
    try {
      const res = await fetch(url, { signal: ctrl.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
      const fresh = doc.getElementById('item-results');
      if (fresh) results.innerHTML = fresh.innerHTML;
      history.replaceState(null, '', url);
    } catch (e) {
      if (e.name !== 'AbortError') console.error(e);
    } finally {
      results.style.opacity = '';
    }
  }

  function search() {
    const params = new URLSearchParams(new FormData(form));
    for (const [k, v] of [...params]) if (!v) params.delete(k);
    const qs = params.toString();
    load(form.action.split('?')[0] + (qs ? '?' + qs : ''));
  }

  q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(search, 300); });
  form.querySelectorAll('[data-live]').forEach(el => el.addEventListener('change', search));
  form.addEventListener('submit', (e) => { e.preventDefault(); clearTimeout(timer); search(); });

  // Pagination links inside the results also load without a full page reload.
  results.addEventListener('click', (e) => {
    const a = e.target.closest('.pagination a, nav a[href*="page="]');
    if (a) { e.preventDefault(); load(a.href); }
  });
})();
</script>
@endpush
