@extends('layouts.app')
@section('title', $product->exists ? 'Edit Item' : 'New Item')

@section('content')
@php
    $handoffToken = $invoiceHandoffToken ?? null;
@endphp
<div class="page-head">
    @if ($handoffToken)
        <a href="{{ route('purchases.index', ['scanner' => 1, 'invoice_review' => $handoffToken]) }}" class="btn btn-ghost" title="Cancel product creation and return to invoice review"><i class="fa-solid fa-arrow-left"></i></a>
    @else
        <a href="{{ route('products.index') }}" class="btn btn-ghost"><i class="fa-solid fa-arrow-left"></i></a>
    @endif
    <h2>{{ $product->exists ? 'Edit: '.$product->name : 'New Item' }}</h2>
</div>

<form class="card card-pad" method="post" enctype="multipart/form-data" id="productForm"
      action="{{ $product->exists ? route('products.update', $product) : route($handoffToken ? 'products.invoice-store' : 'products.store') }}">
    @csrf
    @if ($product->exists) @method('PUT') @endif
    @if ($handoffToken)
        <input type="hidden" name="invoice_handoff_token" value="{{ $handoffToken }}">
        <input type="hidden" name="invoice_row_index" value="{{ $invoiceRowIndex }}">
    @endif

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
            <label class="lbl">Item code *
                <label class="check" style="float:right;font-weight:normal">
                    <input type="checkbox" name="auto_code" value="1" id="fAuto" @checked($handoffToken || old('auto_code', ! $product->exists)) @disabled($handoffToken)> Auto
                </label>
            </label>
            <input class="input" name="code" id="fCode" value="{{ old('code', $product->code) }}" maxlength="40" placeholder="Select category, sub category and brand">
        </div>
        <div class="field"><label class="lbl">Barcode</label><input class="input" name="barcode" value="{{ old('barcode', $product->barcode) }}" maxlength="64" placeholder="Scan or type"></div>
        <div class="field"><label class="lbl">Base unit * <small class="muted">(stock is kept in this unit)</small></label><input class="input" name="unit" id="fUnit" value="{{ old('unit', $product->unit) }}" required maxlength="15" list="units"></div>
    </div>
    <datalist id="units">@foreach (\App\Services\Units::BASE as $u)<option>{{ $u }}</option>@endforeach</datalist>

    <div class="field"><label class="lbl">Product name *</label><input class="input" name="name" id="fName" value="{{ old('name', $product->name) }}" required maxlength="150"></div>

    {{-- 3. Cost -> markup (percent or amount) -> selling price --}}
    @php $mode = old('price_mode', $product->price_mode ?: 'percent'); @endphp
    <div class="grid-3">
        <div class="field">
            <label class="lbl">Cost price {!! $costPct > 0 ? '<small class="muted">(= selling price − '.qty($costPct, 2).'%)</small>' : '*' !!}</label>
            <input class="input" type="number" step="0.01" min="0" name="cost_price" id="fCost" value="{{ old('cost_price', $product->cost_price ?? 0) }}" {{ $costPct > 0 ? 'readonly tabindex=-1' : 'required' }}>
        </div>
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
            <div class="field"><label class="lbl">Opening stock ({{ $currentBranch->name }})</label><input class="input" type="number" step="0.001" name="opening_stock" value="{{ $handoffToken ? 0 : old('opening_stock', 0) }}" @readonly($handoffToken)>
                @if ($handoffToken)<small>Stock will be received when the GRN is submitted.</small>@endif
            </div>
        @endunless
        <div class="field">
            <label class="lbl">Image (max 2 MB)</label>
            <input class="input" type="file" name="image" accept="image/*">
            @if ($product->image)<img src="{{ $product->imageUrl() }}" alt="" style="height:60px;margin-top:8px;border-radius:6px">@endif
        </div>
    </div>

    {{-- 4. Other units: sell / buy in Bundle, Box, ft ... while stock stays in the base unit --}}
    @php
        $unitRows = old('units', $units->map(fn ($u) => ['name' => $u->name, 'factor' => (float) $u->factor, 'sell_price' => $u->sell_price])->all());
    @endphp
    <div class="field">
        <label class="lbl">Other units <small class="muted">– e.g. 1 Bundle = 20 pcs, 1 ft = 0.3048 m. Leave the price blank to use base price × qty.</small></label>
        <table class="table units-table" data-no-stack style="max-width:760px">
            <thead><tr><th>Unit name</th><th>1 unit = how many <span class="base-lbl">{{ $product->unit ?: 'base' }}</span></th><th>Selling price (per unit)</th><th>Cost (auto)</th><th></th></tr></thead>
            <tbody id="unitRows"></tbody>
        </table>
        <button type="button" class="btn btn-sm" id="addUnit"><i class="fa-solid fa-plus"></i> Add unit</button>
        <button type="button" class="btn btn-sm" id="presetUnits" title="Add standard conversions for this base unit"><i class="fa-solid fa-ruler"></i> Add standard conversions</button>
    </div>

    <div class="field">
        <input type="hidden" name="is_active" value="0">
        <label class="check"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $product->is_active))> Active (available for sale)</label>
    </div>

    <button class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Item</button>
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
    const costPct = @json((float) $costPct); // > 0: cost = selling price - costPct %
    const presets = @json(\App\Services\Units::PRESETS);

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
    const costOf = (s) => r2(s * (1 - costPct / 100));
    function calcSell() {
        if (costPct > 0) { cost.value = costOf(+sell.value || 0).toFixed(2); calcMarkup(); return; }
        const c = +cost.value || 0, m = +markup.value || 0;
        sell.value = r2(mode() === 'percent' ? c * (1 + m / 100) : c + m).toFixed(2);
    }
    function calcMarkup() {
        const c = +cost.value || 0, s = +sell.value || 0;
        markup.value = r2(mode() === 'percent' ? (c ? (s - c) / c * 100 : 0) : s - c).toFixed(2);
    }
    cost.addEventListener('input', calcSell);
    if (costPct > 0) {
        // Cost follows the selling price, so the profit box is display-only.
        markup.readOnly = true;
        sell.addEventListener('input', () => { cost.value = costOf(+sell.value || 0).toFixed(2); calcMarkup(); drawUnitCosts(); });
        cost.value = costOf(+sell.value || 0).toFixed(2);
        calcMarkup();
    } else {
        markup.addEventListener('input', calcSell);
        sell.addEventListener('input', calcMarkup);
    }

    // ---- Other units ----
    const unitBody = $('unitRows'), unitInp = $('fUnit');
    let un = 0;
    function addUnitRow(u = {}) {
        const i = un++;
        unitBody.insertAdjacentHTML('beforeend', `<tr>
            <td><input class="input" name="units[${i}][name]" value="${esc(u.name ?? '')}" maxlength="15" placeholder="Bundle" list="units"></td>
            <td><input class="input u-f" type="number" step="0.0001" min="0.0001" name="units[${i}][factor]" value="${u.factor ?? ''}" placeholder="20"></td>
            <td><input class="input u-p" type="number" step="0.01" min="0" name="units[${i}][sell_price]" value="${u.sell_price ?? ''}"></td>
            <td class="num u-c muted"></td>
            <td><button type="button" class="del" title="Remove"><i class="fa-regular fa-trash-can"></i></button></td></tr>`);
        drawUnitCosts();
    }
    function drawUnitCosts() {
        const base = +sell.value || 0;
        unitBody.querySelectorAll('tr').forEach((tr) => {
            const f = +tr.querySelector('.u-f').value || 0;
            const pInp = tr.querySelector('.u-p');
            pInp.placeholder = f ? money(r2(base * f)) : '';
            const price = pInp.value !== '' ? +pInp.value : r2(base * f);
            tr.querySelector('.u-c').textContent = costPct > 0 && f ? money(costOf(price)) : (f ? money(r2((+cost.value || 0) * f)) : '');
        });
        document.querySelectorAll('.base-lbl').forEach((x) => { x.textContent = unitInp.value || 'base'; });
    }
    @json(array_values($unitRows)).forEach(addUnitRow);
    $('addUnit').addEventListener('click', () => { addUnitRow(); unitBody.lastElementChild.querySelector('input').focus(); });
    $('presetUnits').addEventListener('click', () => {
        const list = presets[(unitInp.value || '').trim().toLowerCase()];
        if (!list) { toast(`No standard conversions for "${unitInp.value}". Use Add unit (e.g. Bundle = 20).`, 'warn', 4000); return; }
        const have = [...unitBody.querySelectorAll('input[name$="[name]"]')].map((x) => x.value.trim().toLowerCase());
        Object.entries(list).forEach(([name, factor]) => { if (!have.includes(name)) addUnitRow({ name, factor }); });
    });
    unitBody.addEventListener('input', drawUnitCosts);
    unitBody.addEventListener('click', (e) => { if (e.target.closest('.del')) { e.target.closest('tr').remove(); drawUnitCosts(); } });
    unitInp.addEventListener('input', drawUnitCosts);
    sell.addEventListener('input', drawUnitCosts);
    cost.addEventListener('input', drawUnitCosts);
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
