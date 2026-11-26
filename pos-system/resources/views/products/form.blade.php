@extends('layouts.app')
@section('title', $product->exists ? 'Edit Product' : 'New Product')

@section('content')
<div class="page-head">
    <a href="{{ route('products.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    <h2>{{ $product->exists ? 'Edit: '.$product->name : 'New Product' }}</h2>
</div>

<form class="card card-pad" method="post" enctype="multipart/form-data" id="productForm"
      action="{{ $product->exists ? route('products.update', $product) : route('products.store') }}">
    @csrf
    @if ($product->exists) @method('PUT') @endif

    {{-- 1. Category -> Sub category -> Brand (these build the product code) --}}
    <div class="grid-3">
        <div class="field">
            <label class="lbl">Category *</label>
            <select class="input" name="category_id" id="fCat" required>
                <option value="">-- Select category --</option>
                @foreach ($categories as $c)
                    <option value="{{ $c->id }}" data-code="{{ $c->code }}" @selected(old('category_id', $product->category_id) == $c->id)>{{ $c->name }} ({{ $c->code }})</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="lbl">Sub category *
                <a href="#" class="quick-add" data-kind="sub" title="Add sub category"><i class="fa-solid fa-circle-plus"></i></a></label>
            <select class="input" name="sub_category_id" id="fSub" required data-selected="{{ old('sub_category_id', $product->sub_category_id) }}">
                <option value="">-- Select category first --</option>
            </select>
        </div>
        <div class="field">
            <label class="lbl">Brand *
                <a href="#" class="quick-add" data-kind="brand" title="Add brand"><i class="fa-solid fa-circle-plus"></i></a></label>
            <select class="input" name="brand_id" id="fBrand" required>
                <option value="">-- Select brand --</option>
                @foreach ($brands as $b)
                    <option value="{{ $b->id }}" data-code="{{ $b->code }}" @selected(old('brand_id', $product->brand_id) == $b->id)>{{ $b->name }} ({{ $b->code }})</option>
                @endforeach
            </select>
        </div>
    </div>

    {{-- 2. Code / barcode / unit --}}
    <div class="grid-3">
        <div class="field">
            <label class="lbl">Product code *
                <label class="check" style="float:right;font-weight:normal">
                    <input type="checkbox" name="auto_code" value="1" id="fAuto" @checked(old('auto_code', ! $product->exists))> Auto
                </label>
            </label>
            <input class="input" name="code" id="fCode" value="{{ old('code', $product->code) }}" maxlength="40" placeholder="Select category, sub category and brand">
        </div>
        <div class="field"><label class="lbl">Barcode</label><input class="input" name="barcode" value="{{ old('barcode', $product->barcode) }}" maxlength="64" placeholder="Scan or type"></div>
        <div class="field"><label class="lbl">Unit *</label><input class="input" name="unit" value="{{ old('unit', $product->unit) }}" required maxlength="15" list="units"></div>
    </div>
    <datalist id="units"><option>pcs</option><option>bag</option><option>box</option><option>kg</option><option>m</option><option>ft</option><option>l</option><option>roll</option><option>set</option><option>can</option><option>cube</option></datalist>

    <div class="field"><label class="lbl">Product name *</label><input class="input" name="name" id="fName" value="{{ old('name', $product->name) }}" required maxlength="150"></div>

    {{-- 3. Cost -> markup (percent or amount) -> selling price --}}
    @php $mode = old('price_mode', $product->price_mode ?: 'percent'); @endphp
    <div class="grid-3">
        <div class="field"><label class="lbl">Cost price *</label><input class="input" type="number" step="0.01" min="0" name="cost_price" id="fCost" value="{{ old('cost_price', $product->cost_price ?? 0) }}" required></div>
        <div class="field">
            <label class="lbl">Profit
                <span style="float:right;font-weight:normal">
                    <label class="check"><input type="radio" name="price_mode" value="percent" @checked($mode === 'percent')> %</label>
                    &nbsp;<label class="check"><input type="radio" name="price_mode" value="amount" @checked($mode === 'amount')> Amount</label>
                </span>
            </label>
            <input class="input" type="number" step="0.01" min="0" name="markup_value" id="fMarkup" value="{{ old('markup_value', $product->markup_value ?? 0) }}">
        </div>
        <div class="field"><label class="lbl">Selling price *</label><input class="input" type="number" step="0.01" min="0" name="sell_price" id="fSell" value="{{ old('sell_price', $product->sell_price ?? 0) }}" required></div>
    </div>

    <div class="grid-3">
        <div class="field"><label class="lbl">Re-order level</label><input class="input" type="number" step="0.001" min="0" name="reorder_level" value="{{ old('reorder_level', $product->reorder_level ?? 0) }}"></div>
        @unless ($product->exists)
            <div class="field"><label class="lbl">Opening stock ({{ $currentBranch->name }})</label><input class="input" type="number" step="0.001" name="opening_stock" value="{{ old('opening_stock', 0) }}"></div>
        @endunless
        <div class="field">
            <label class="lbl">Image (max 2 MB)</label>
            <input class="input" type="file" name="image" accept="image/*">
            @if ($product->image)<img src="{{ $product->imageUrl() }}" alt="" style="height:60px;margin-top:8px;border-radius:6px">@endif
        </div>
    </div>

    <div class="field">
        <input type="hidden" name="is_active" value="0">
        <label class="check"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $product->is_active))> Active (available for sale)</label>
    </div>

    <button class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Product</button>
</form>

{{-- Quick add sub category / brand without leaving the form --}}
<div class="modal-bg" id="mQuick">
    <div class="modal">
        <form id="quickForm">
            <div class="modal-head"><h3 id="quickTitle">Add</h3><button type="button" class="x" data-close>&times;</button></div>
            <div class="modal-body">
                <div class="grid-2">
                    <div class="field"><label class="lbl">Name *</label><input class="input" name="name" required maxlength="80" autofocus></div>
                    <div class="field"><label class="lbl">Code (blank = first 2 letters)</label><input class="input" name="code" maxlength="4" style="text-transform:uppercase"></div>
                </div>
            </div>
            <div class="modal-foot"><button type="button" class="btn" data-close>Cancel</button><button class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const subs = @json($subCategories);
    const $ = (id) => document.getElementById(id);
    const cat = $('fCat'), sub = $('fSub'), brand = $('fBrand'), code = $('fCode'), auto = $('fAuto');
    const cost = $('fCost'), markup = $('fMarkup'), sell = $('fSell'), name = $('fName');
    const productId = @json($product->id);

    // ---- First letter of the name is always a capital ----
    name.addEventListener('blur', () => {
        const v = name.value.trim().replace(/\s+/g, ' ');
        name.value = v ? v.charAt(0).toUpperCase() + v.slice(1) : '';
    });

    // ---- Sub categories follow the category ----
    function fillSubs(selected) {
        const list = subs.filter((s) => String(s.category_id) === cat.value);
        sub.innerHTML = `<option value="">${cat.value ? (list.length ? '-- Select sub category --' : 'No sub categories – add one (+)') : '-- Select category first --'}</option>`
            + list.map((s) => `<option value="${s.id}" ${String(s.id) === String(selected) ? 'selected' : ''}>${esc(s.name)} (${esc(s.code)})</option>`).join('');
    }
    fillSubs(sub.dataset.selected);

    // ---- Product code: category + sub category + brand codes + running number ----
    async function refreshCode() {
        code.readOnly = auto.checked;
        if (!auto.checked) return;
        if (!cat.value || !sub.value || !brand.value) { code.value = ''; return; }
        try {
            const q = new URLSearchParams({ category_id: cat.value, sub_category_id: sub.value, brand_id: brand.value, product_id: productId ?? '' });
            code.value = (await api(@json(route('products.next-code')) + '?' + q)).code;
        } catch (e) { toast(e.message, 'err'); }
    }
    cat.addEventListener('change', () => { fillSubs(); refreshCode(); });
    sub.addEventListener('change', refreshCode);
    brand.addEventListener('change', refreshCode);
    auto.addEventListener('change', refreshCode);
    refreshCode();

    // ---- Selling price = cost + markup (percent or amount); typing a price updates the markup ----
    const mode = () => document.querySelector('input[name=price_mode]:checked').value;
    const r2 = (n) => Math.round(n * 100) / 100;
    function calcSell() {
        const c = +cost.value || 0, m = +markup.value || 0;
        sell.value = r2(mode() === 'percent' ? c * (1 + m / 100) : c + m).toFixed(2);
    }
    function calcMarkup() {
        const c = +cost.value || 0, s = +sell.value || 0;
        markup.value = r2(mode() === 'percent' ? (c ? (s - c) / c * 100 : 0) : s - c).toFixed(2);
    }
    cost.addEventListener('input', calcSell);
    markup.addEventListener('input', calcSell);
    sell.addEventListener('input', calcMarkup);
    document.querySelectorAll('input[name=price_mode]').forEach((r) => r.addEventListener('change', calcMarkup));

    // ---- Quick add sub category / brand ----
    let kind = null;
    const qf = $('quickForm');
    document.querySelectorAll('.quick-add').forEach((a) => a.addEventListener('click', (e) => {
        e.preventDefault();
        kind = a.dataset.kind;
        if (kind === 'sub' && !cat.value) { toast('Select a category first.', 'warn'); return; }
        $('quickTitle').textContent = kind === 'sub' ? `New sub category – ${cat.selectedOptions[0].text}` : 'New brand';
        qf.reset();
        openModal('mQuick');
    }));
    qf.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = { name: qf.elements.name.value, code: qf.elements.code.value, is_active: 1 };
        try {
            if (kind === 'sub') {
                const s = await api(@json(route('sub-categories.store')), { method: 'POST', body: { ...body, category_id: cat.value } });
                subs.push(s);
                fillSubs(s.id);
            } else {
                const b = await api(@json(route('brands.store')), { method: 'POST', body });
                brand.add(new Option(`${b.name} (${b.code})`, b.id, true, true));
                brand.lastElementChild.dataset.code = b.code;
            }
            closeModal('mQuick');
            toast('Added.');
            refreshCode();
        } catch (err) { toast(err.message, 'err'); }
    });
})();
</script>
@endpush
